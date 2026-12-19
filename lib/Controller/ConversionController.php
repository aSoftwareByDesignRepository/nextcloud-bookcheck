<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ConversionException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\ConversionService;
use OCA\BookCheck\Service\ConvertedFileResponse;
use OCA\BookCheck\Service\StreamResponseFactory;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-29: conversion capability, job lifecycle, download and explicit
 * save-copy. No agent/MCP conversion route exists in 1.0.
 */
class ConversionController extends Controller
{
	public function __construct(
		IRequest $request,
		private ConversionService $conversions,
		private StreamResponseFactory $streamFactory,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function capability(): DataResponse
	{
		return new DataResponse(['ok' => true, 'capability' => $this->conversions->capability()]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'conversion-create', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function create(string $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId) {
			$target = $this->request->getParam('target');
			if (!is_string($target) || trim($target) === '') {
				throw new ValidationException('Choose a format.', ['target' => 'required']);
			}
			$clientRequestId = $this->request->getParam('clientRequestId');
			$clientRequestId = is_string($clientRequestId) && $clientRequestId !== '' ? mb_substr($clientRequestId, 0, 64) : null;
			return ['job' => $this->conversions->createJob($this->uid(), $this->id($bookId), $target, $clientRequestId)];
		});
	}

	#[NoAdminRequired]
	public function index(string $bookId): DataResponse
	{
		return $this->wrap(fn() => ['jobs' => $this->conversions->listForBook($this->uid(), $this->id($bookId))]);
	}

	#[NoAdminRequired]
	public function show(string $jobId): DataResponse
	{
		return $this->wrap(fn() => ['job' => $this->conversions->getJob($this->uid(), $this->id($jobId))]);
	}

	#[NoAdminRequired]
	public function cancel(string $jobId): DataResponse
	{
		return $this->wrap(fn() => ['job' => $this->conversions->cancel($this->uid(), $this->id($jobId))]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'conversion-download', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function download(string $jobId): Http\Response
	{
		try {
			$download = $this->conversions->download($this->uid(), $this->id($jobId));
			$rangeHeader = $this->request->getHeader('Range');
			$range = $rangeHeader !== '' ? $this->streamFactory->parseRange($rangeHeader, $download['size']) : null;
			if ($range === false) {
				return new DataResponse(['error' => 'range_not_satisfiable'], Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE);
			}
			return new ConvertedFileResponse(
				$download['simpleFile'],
				$download['mime'],
				$download['filename'],
				$download['size'],
				$range,
				$range !== null ? Http::STATUS_PARTIAL_CONTENT : Http::STATUS_OK,
			);
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck conversion download failed', ['exception' => $e]);
			return $this->notFound();
		}
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'conversion-save', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function saveCopy(string $jobId): DataResponse
	{
		return $this->wrap(function () use ($jobId) {
			$folderFileId = $this->request->getParam('folderFileId');
			if (!is_numeric($folderFileId)) {
				throw new ValidationException('Choose a destination folder.', ['folderFileId' => 'invalid']);
			}
			return ['saved' => $this->conversions->saveCopy($this->uid(), $this->id($jobId), (int)$folderFileId)];
		});
	}

	private function id(string $raw): int
	{
		if (!ctype_digit($raw) || (int)$raw < 1) {
			throw new NotFoundException();
		}
		return (int)$raw;
	}

	private function uid(): string
	{
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function notFound(): DataResponse
	{
		return new DataResponse([
			'ok' => false,
			'success' => false,
			'error' => 'not_found',
			'message' => 'Not found.',
			'fields' => (object)[],
		], Http::STATUS_NOT_FOUND);
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ConversionException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => $e->getConversionCode(),
				'message' => $e->getMessage(),
				'fields' => (object)[],
			], $e->getHttpStatus());
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck conversion API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.',
				'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
