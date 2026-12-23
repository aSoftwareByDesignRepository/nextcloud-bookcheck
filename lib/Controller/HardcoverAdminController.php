<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\SecretUnavailableException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\HardcoverService;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-14 Hardcover settings API. The token is write-only: no response ever
 * echoes it, and validation reports only success/failure.
 */
class HardcoverAdminController extends Controller
{
	public function __construct(
		IRequest $request,
		private HardcoverService $hardcover,
		private IntegrationPermissionService $permissions,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function overview(): DataResponse
	{
		return $this->wrap(fn() => [
			'settings' => $this->hardcover->summary($this->uid()),
			'matches' => $this->hardcover->matches($this->uid())['books'],
		]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function saveSettings(): DataResponse
	{
		return $this->wrap(function (): array {
			$input = $this->request->getParams();
			unset($input['_route'], $input['_method']);
			return ['settings' => $this->hardcover->saveSettings($this->uid(), $input)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function validateToken(): DataResponse
	{
		return $this->wrap(fn() => $this->hardcover->validateToken($this->uid()));
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function syncNow(): DataResponse
	{
		return $this->wrap(function (): array {
			$enqueued = $this->hardcover->enqueueRecent($this->uid());
			$result = $this->hardcover->processQueue($this->uid());
			return array_merge(['enqueued' => $enqueued], $result, ['summary' => $this->hardcover->summary($this->uid())]);
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function enqueue(int $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId): array {
			$this->hardcover->enqueue($this->uid(), $bookId, 'manual');
			return ['queued' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function pullPreview(): DataResponse
	{
		return $this->wrap(fn() => ['preview' => $this->hardcover->pullPreview($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function pullImport(): DataResponse
	{
		return $this->wrap(function (): array {
			$ids = $this->request->getParam('hardcoverIds', []);
			$ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];
			$importProgress = in_array((string)$this->request->getParam('importProgress', '0'), ['1', 'true'], true);
			return ['result' => $this->hardcover->importPull($this->uid(), $ids, $importProgress)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function saveMatch(int $bookId): DataResponse
	{
		return $this->wrap(function () use ($bookId): array {
			$id = $this->request->getParam('hardcoverBookId');
			if (!is_numeric($id)) {
				throw new ValidationException('Enter a numeric Hardcover book id.', ['hardcoverBookId' => 'invalid']);
			}
			$slug = $this->request->getParam('slug');
			return ['match' => $this->hardcover->saveProviderId($this->uid(), $bookId, (int)$id, is_string($slug) ? $slug : null)];
		});
	}

	#[NoAdminRequired]
	public function permission(): DataResponse
	{
		return $this->wrap(fn() => ['allowed' => $this->permissions->isAllowed($this->uid(), IntegrationPermissionService::HARDCOVER)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'hardcover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function setPermission(): DataResponse
	{
		return $this->wrap(function (): array {
			$target = (string)$this->request->getParam('userId', '');
			$allowed = in_array((string)$this->request->getParam('allowed', '0'), ['1', 'true', 'yes'], true);
			$this->permissions->setForUser($this->uid(), $target, IntegrationPermissionService::HARDCOVER, $allowed);
			return ['userId' => $target, 'allowed' => $allowed];
		});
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
		} catch (SecretUnavailableException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'secret_unavailable',
				'message' => 'The stored token can no longer be read. Enter it again.',
				'fields' => (object)['token' => 'reenter'],
			], Http::STATUS_CONFLICT);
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
			$this->logger->error('BookCheck Hardcover API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'The request could not be completed.', 'fields' => (object)[],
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
}
