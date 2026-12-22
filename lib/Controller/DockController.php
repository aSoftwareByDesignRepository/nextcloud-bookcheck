<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\DockService;
use OCA\BookCheck\Support\ScalarValue;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-03 Library Dock API. Every id is owner-scoped in DockService; a foreign
 * dock/item id is the same uniform 404 as a missing one.
 */
class DockController extends Controller
{
	public function __construct(
		IRequest $request,
		private DockService $docks,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		return $this->wrap(fn() => ['docks' => $this->docks->listDocks($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function create(): DataResponse
	{
		return $this->wrap(function () {
			$rootFileId = $this->intParam('rootFileId');
			$libraryId = $this->intParam('libraryId');
			$options = [];
			foreach (['destinationFileId', 'enabled', 'autoFetch', 'autoFile', 'confidenceThreshold', 'metadataMode', 'joinMatching', 'keepOriginal'] as $key) {
				$value = $this->request->getParam($key);
				if ($value !== null) {
					$options[$key] = $value;
				}
			}
			return ['dock' => $this->docks->createDock($this->uid(), $rootFileId, $libraryId, ScalarValue::string($this->request->getParam('name', '')), $options)];
		});
	}

	#[NoAdminRequired]
	public function show(int $dockId): DataResponse
	{
		return $this->wrap(fn() => ['dock' => $this->docks->getDock($this->uid(), $dockId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function update(int $dockId): DataResponse
	{
		return $this->wrap(function () use ($dockId) {
			$fields = [];
			foreach (['name', 'libraryId', 'destinationFileId', 'enabled', 'autoFetch', 'autoFile', 'confidenceThreshold', 'metadataMode', 'joinMatching', 'keepOriginal'] as $key) {
				$value = $this->request->getParam($key);
				if ($value !== null) {
					$fields[$key] = $value;
				}
			}
			return ['dock' => $this->docks->updateDock($this->uid(), $dockId, $fields)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function destroy(int $dockId): DataResponse
	{
		return $this->wrap(function () use ($dockId) {
			$this->docks->deleteDock($this->uid(), $dockId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-scan', userLimit: 6, userPeriod: 60, ipLimit: 12, ipPeriod: 60)]
	public function scan(int $dockId): DataResponse
	{
		return $this->wrap(fn() => ['scan' => $this->docks->scanDock($this->uid(), $dockId)]);
	}

	#[NoAdminRequired]
	public function items(int $dockId): DataResponse
	{
		return $this->wrap(function () use ($dockId) {
			$status = ScalarValue::string($this->request->getParam('status', 'all'));
			$query = ScalarValue::string($this->request->getParam('q', ''));
			$limitRaw = $this->request->getParam('limit', 50);
			$limit = is_numeric($limitRaw) ? (int)$limitRaw : 50;
			return ['items' => $this->docks->listItems($this->uid(), $dockId, $status, $query, $limit)];
		});
	}

	#[NoAdminRequired]
	public function item(int $itemId): DataResponse
	{
		return $this->wrap(fn() => ['item' => $this->docks->getItem($this->uid(), $itemId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function updateItem(int $itemId): DataResponse
	{
		return $this->wrap(function () use ($itemId) {
			$fields = [];
			if ($this->request->getParam('destinationFileId') !== null) {
				$fields['destinationFileId'] = $this->request->getParam('destinationFileId');
			}
			$selected = $this->request->getParam('selected');
			if (is_array($selected)) {
				$fields['selected'] = $selected;
			}
			return ['item' => $this->docks->updateItem($this->uid(), $itemId, $fields)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function apply(int $itemId): DataResponse
	{
		return $this->wrap(fn() => ['item' => $this->docks->applyItem($this->uid(), $itemId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function retry(int $itemId): DataResponse
	{
		return $this->wrap(fn() => ['item' => $this->docks->retryItem($this->uid(), $itemId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function discard(int $itemId): DataResponse
	{
		return $this->wrap(fn() => ['item' => $this->docks->discardItem($this->uid(), $itemId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function file(int $itemId): DataResponse
	{
		return $this->wrap(fn() => $this->docks->fileItem($this->uid(), $itemId));
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function resolve(int $itemId): DataResponse
	{
		return $this->wrap(function () use ($itemId) {
			$resolution = ScalarValue::string($this->request->getParam('resolution', ''));
			return ['result' => $this->docks->resolveItem($this->uid(), $itemId, $resolution)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function bulk(int $dockId): DataResponse
	{
		return $this->wrap(function () use ($dockId) {
			$action = ScalarValue::string($this->request->getParam('action', ''));
			$ids = $this->request->getParam('itemIds');
			$ids = is_array($ids) ? $ids : [];
			return $this->docks->bulk($this->uid(), $dockId, $action, $ids);
		});
	}

	/**
	 * AC-03-5: items in shared dock folders that a library manager may file
	 * for another user. Only items whose source the manager can read appear.
	 */
	#[NoAdminRequired]
	public function managerQueue(): DataResponse
	{
		return $this->wrap(function () {
			$status = ScalarValue::string($this->request->getParam('status', 'all'));
			$limitRaw = $this->request->getParam('limit', 50);
			$limit = is_numeric($limitRaw) ? (int)$limitRaw : 50;
			return ['items' => $this->docks->managerQueue($this->uid(), $status, $limit)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'dock-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function managerFile(int $itemId): DataResponse
	{
		return $this->wrap(fn() => $this->docks->fileItemAsManager($this->uid(), $itemId));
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
		} catch (ForbiddenException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'forbidden',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_FORBIDDEN);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck dock API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'The dock action failed. Try again.', 'fields' => (object)[],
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
