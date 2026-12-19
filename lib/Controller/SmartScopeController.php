<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\SmartScopeService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-09: smart scopes are owner-only in 1.0. Every ID-bearing action checks
 * ownership; foreign ids are uniform 404.
 */
class SmartScopeController extends Controller
{
	public function __construct(
		IRequest $request,
		private SmartScopeService $scopes,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		return $this->wrap(fn() => ['scopes' => $this->scopes->listScopes($this->uid())]);
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		return $this->wrap(function () {
			$name = ScalarValue::string($this->request->getParam('name', ''));
			$rules = $this->request->getParam('rules');
			return ['scope' => $this->scopes->createScope($this->uid(), $name, $rules)];
		});
	}

	#[NoAdminRequired]
	public function preview(): DataResponse
	{
		return $this->wrap(function () {
			$rules = $this->request->getParam('rules');
			return $this->scopes->preview($this->uid(), $rules);
		});
	}

	#[NoAdminRequired]
	public function show(string $scopeId): DataResponse
	{
		return $this->wrap(fn() => ['scope' => $this->scopes->getScope($this->uid(), $this->id($scopeId))]);
	}

	#[NoAdminRequired]
	public function update(string $scopeId): DataResponse
	{
		return $this->wrap(function () use ($scopeId) {
			$fields = [];
			foreach (['name', 'rules'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['scope' => $this->scopes->updateScope($this->uid(), $this->id($scopeId), $fields)];
		});
	}

	#[NoAdminRequired]
	public function destroy(string $scopeId): DataResponse
	{
		return $this->wrap(function () use ($scopeId) {
			$this->scopes->deleteScope($this->uid(), $this->id($scopeId));
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function results(string $scopeId): DataResponse
	{
		return $this->wrap(function () use ($scopeId) {
			$limit = $this->request->getParam('limit', '100');
			$offset = $this->request->getParam('offset', '0');
			return $this->scopes->results(
				$this->uid(),
				$this->id($scopeId),
				is_numeric($limit) ? (int)$limit : 100,
				is_numeric($offset) ? (int)$offset : 0,
			);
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

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'not_found',
				'message' => 'Not found.',
				'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck smart scope API failed', ['exception' => $e]);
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
