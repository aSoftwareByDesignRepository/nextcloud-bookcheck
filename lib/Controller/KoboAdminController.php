<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KoboService;
use OCA\BookCheck\Service\KoboTokenService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-12 web settings API: paired Kobo devices, per-user sync preferences and
 * the activity log. Token values are returned exactly once (create only).
 */
class KoboAdminController extends Controller
{
	public function __construct(
		IRequest $request,
		private KoboTokenService $tokens,
		private KoboService $kobo,
		private IntegrationPermissionService $permissions,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function devices(): DataResponse
	{
		return $this->wrap(fn() => [
			'devices' => $this->tokens->listDevices($this->uid()),
			'permission' => $this->permissions->isAllowed($this->uid(), IntegrationPermissionService::KOBO),
			'preferences' => $this->kobo->prefs($this->uid()),
		]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'kobo-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function createDevice(): DataResponse
	{
		return $this->wrap(function (): array {
			if (!$this->permissions->isAllowed($this->uid(), IntegrationPermissionService::KOBO)) {
				throw new ForbiddenException('Kobo sync is not enabled for your account.');
			}
			$name = $this->request->getParam('name', 'Kobo');
			$created = $this->tokens->createDevice($this->uid(), is_string($name) ? $name : 'Kobo');
			return [
				'device' => $created['device'],
				// Shown exactly once; only the hash is stored.
				'token' => $created['token'],
				'syncUrl' => $this->kobo->koboBase($created['token']),
				'devices' => $this->tokens->listDevices($this->uid()),
			];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'kobo-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function renameDevice(int $deviceId): DataResponse
	{
		return $this->wrap(function () use ($deviceId): array {
			$name = $this->request->getParam('name', '');
			return ['device' => $this->tokens->renameDevice($this->uid(), $deviceId, is_string($name) ? $name : '')];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'kobo-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function revokeDevice(int $deviceId): DataResponse
	{
		return $this->wrap(function () use ($deviceId): array {
			$this->tokens->revokeDevice($this->uid(), $deviceId);
			return ['revoked' => true, 'devices' => $this->tokens->listDevices($this->uid())];
		});
	}

	#[NoAdminRequired]
	public function preferences(): DataResponse
	{
		return $this->wrap(fn() => ['preferences' => $this->kobo->prefs($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'kobo-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function savePreferences(): DataResponse
	{
		return $this->wrap(function (): array {
			$input = $this->request->getParams();
			unset($input['_route'], $input['_method']);
			return ['preferences' => $this->kobo->savePrefs($this->uid(), $input)];
		});
	}

	#[NoAdminRequired]
	public function activity(): DataResponse
	{
		return $this->wrap(function (): array {
			$failures = (string)$this->request->getParam('failures', '') === '1';
			return ['activity' => $this->kobo->activity($this->uid(), $failures)];
		});
	}

	#[NoAdminRequired]
	public function permission(): DataResponse
	{
		return $this->wrap(fn() => [
			'allowed' => $this->permissions->isAllowed($this->uid(), IntegrationPermissionService::KOBO),
		]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'kobo-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function setPermission(): DataResponse
	{
		return $this->wrap(function (): array {
			$target = (string)$this->request->getParam('userId', '');
			$allowed = in_array((string)$this->request->getParam('allowed', '0'), ['1', 'true', 'yes'], true);
			$this->permissions->setForUser($this->uid(), $target, IntegrationPermissionService::KOBO, $allowed);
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
			$this->logger->error('BookCheck Kobo API failed', ['exception' => $e]);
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
