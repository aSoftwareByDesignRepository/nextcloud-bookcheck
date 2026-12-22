<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\CalibreImportService;
use OCA\BookCheck\Support\ScalarValue;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-03 Calibre migration API: preview, chunked apply, cancel, report.
 * The source folder is read-only; files are only copied to the target library.
 */
class CalibreImportController extends Controller
{
	public function __construct(
		IRequest $request,
		private CalibreImportService $imports,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'calibre-preview', userLimit: 6, userPeriod: 60, ipLimit: 12, ipPeriod: 60)]
	public function preview(): DataResponse
	{
		return $this->wrap(function () {
			return $this->imports->preview($this->uid(), $this->intParam('sourceFolderId'), [
				'libraryId' => $this->request->getParam('libraryId'),
				'columnMapping' => $this->request->getParam('columnMapping'),
			]);
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'calibre-import', userLimit: 6, userPeriod: 60, ipLimit: 12, ipPeriod: 60)]
	public function start(): DataResponse
	{
		return $this->wrap(function () {
			$run = $this->imports->start($this->uid(), $this->intParam('sourceFolderId'), $this->intParam('libraryId'), [
				'columnMapping' => $this->request->getParam('columnMapping'),
			]);
			return ['run' => $run];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'calibre-import', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function apply(int $runId): DataResponse
	{
		return $this->wrap(fn() => ['run' => $this->imports->applyChunk($this->uid(), $runId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'calibre-import', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function cancel(int $runId): DataResponse
	{
		return $this->wrap(fn() => ['run' => $this->imports->cancel($this->uid(), $runId)]);
	}

	#[NoAdminRequired]
	public function show(int $runId): DataResponse
	{
		return $this->wrap(fn() => ['run' => $this->imports->getRun($this->uid(), $runId)]);
	}

	#[NoAdminRequired]
	public function checksum(): DataResponse
	{
		return $this->wrap(fn() => ['checksum' => $this->imports->folderChecksum($this->uid(), $this->intParam('sourceFolderId'))]);
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'validation_error',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck Calibre import API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'The import action failed. Try again.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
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

	private function intParam(string $name): int
	{
		$raw = $this->request->getParam($name);
		if (!is_numeric($raw) || (int)$raw < 1) {
			throw new ValidationException('Choose a valid item.', [$name => 'invalid']);
		}
		return (int)$raw;
	}
}
