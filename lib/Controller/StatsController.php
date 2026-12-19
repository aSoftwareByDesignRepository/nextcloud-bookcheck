<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\StatsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-10: dashboard summary, goals, reading log and Year in Review.
 * Per-user only; no admin content view, no telemetry.
 */
class StatsController extends Controller
{
	public function __construct(
		IRequest $request,
		private StatsService $stats,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function summary(): DataResponse
	{
		return $this->wrap(fn() => ['summary' => $this->stats->summary($this->uid())]);
	}

	#[NoAdminRequired]
	public function log(): DataResponse
	{
		return $this->wrap(function () {
			$from = $this->optionalInt('from');
			$to = $this->optionalInt('to');
			$limit = $this->optionalInt('limit') ?? 100;
			return ['sessions' => $this->stats->log($this->uid(), $from, $to, $limit)];
		});
	}

	#[NoAdminRequired]
	public function addSession(): DataResponse
	{
		return $this->wrap(function () {
			$bookId = $this->requiredInt('bookId');
			$startedAt = $this->requiredInt('startedAt');
			$seconds = $this->requiredInt('seconds');
			return ['session' => $this->stats->addManualSession($this->uid(), $bookId, $startedAt, $seconds)];
		});
	}

	#[NoAdminRequired]
	public function updateSession(string $sessionId): DataResponse
	{
		return $this->wrap(function () use ($sessionId) {
			$fields = [];
			foreach (['seconds', 'startedAt'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['session' => $this->stats->updateSession($this->uid(), $this->id($sessionId), $fields)];
		});
	}

	#[NoAdminRequired]
	public function deleteSession(string $sessionId): DataResponse
	{
		return $this->wrap(function () use ($sessionId) {
			$this->stats->deleteSession($this->uid(), $this->id($sessionId));
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function goals(): DataResponse
	{
		return $this->wrap(fn() => ['goals' => $this->stats->getGoals($this->uid())]);
	}

	#[NoAdminRequired]
	public function saveGoals(): DataResponse
	{
		return $this->wrap(function () {
			$fields = [];
			foreach (['dailyMinutes', 'dailyPages', 'annualBooks'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['goals' => $this->stats->saveGoals($this->uid(), $fields)];
		});
	}

	#[NoAdminRequired]
	public function year(string $year): DataResponse
	{
		return $this->wrap(function () use ($year) {
			if (!ctype_digit($year)) {
				throw new ValidationException('Choose a valid year.', ['year' => 'invalid']);
			}
			return ['review' => $this->stats->yearInReview($this->uid(), (int)$year)];
		});
	}

	#[NoAdminRequired]
	public function export(): Http\Response
	{
		try {
			$format = ScalarValue::string($this->request->getParam('format', 'csv'));
			$export = $this->stats->export($this->uid(), $format);
			return new DataDownloadResponse($export['body'], $export['filename'], $export['contentType']);
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	private function uid(): string
	{
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function id(string $raw): int
	{
		if (!ctype_digit($raw) || (int)$raw < 1) {
			throw new NotFoundException();
		}
		return (int)$raw;
	}

	private function requiredInt(string $name): int
	{
		$value = $this->optionalInt($name);
		if ($value === null) {
			throw new ValidationException('This field is required.', [$name => 'required']);
		}
		return $value;
	}

	private function optionalInt(string $name): ?int
	{
		$raw = $this->request->getParam($name);
		if ($raw === null || $raw === '') {
			return null;
		}
		if (!is_numeric($raw)) {
			throw new ValidationException('Enter a number.', [$name => 'invalid']);
		}
		return (int)$raw;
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
			$this->logger->error('BookCheck stats API failed', ['exception' => $e]);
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
