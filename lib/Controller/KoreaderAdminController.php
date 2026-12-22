<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KoreaderService;
use OCA\BookCheck\Service\TempFileDownloadResponse;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-13 web settings API: KOReader device credentials, preferences, sync
 * summary and the bundled Lua plugin download. Credentials are shown once.
 */
class KoreaderAdminController extends Controller
{
	public function __construct(
		IRequest $request,
		private KoreaderService $koreader,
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
			'devices' => $this->koreader->listDevices($this->uid()),
			'permission' => $this->permissions->isAllowed($this->uid(), IntegrationPermissionService::KOREADER),
			'preferences' => $this->koreader->prefs($this->uid()),
			'summary' => $this->koreader->summary($this->uid()),
			'pluginVersion' => $this->pluginVersion(),
		]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function createDevice(): DataResponse
	{
		return $this->wrap(function (): array {
			if (!$this->permissions->isAllowed($this->uid(), IntegrationPermissionService::KOREADER)) {
				throw new ForbiddenException('KOReader sync is not enabled for your account.');
			}
			$name = $this->request->getParam('name', 'KOReader');
			$created = $this->koreader->createDevice($this->uid(), is_string($name) ? $name : 'KOReader');
			return [
				'device' => $created['device'],
				// Shown exactly once; only the hash is stored.
				'credential' => $created['credential'],
				'devices' => $this->koreader->listDevices($this->uid()),
			];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function renameDevice(int $deviceId): DataResponse
	{
		return $this->wrap(function () use ($deviceId): array {
			$name = $this->request->getParam('name', '');
			return ['device' => $this->koreader->renameDevice($this->uid(), $deviceId, is_string($name) ? $name : '')];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function revokeDevice(int $deviceId): DataResponse
	{
		return $this->wrap(function () use ($deviceId): array {
			$this->koreader->revokeDevice($this->uid(), $deviceId);
			return ['revoked' => true, 'devices' => $this->koreader->listDevices($this->uid())];
		});
	}

	#[NoAdminRequired]
	public function preferences(): DataResponse
	{
		return $this->wrap(fn() => ['preferences' => $this->koreader->prefs($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function savePreferences(): DataResponse
	{
		return $this->wrap(function (): array {
			$input = $this->request->getParams();
			unset($input['_route'], $input['_method']);
			return ['preferences' => $this->koreader->savePrefs($this->uid(), $input)];
		});
	}

	#[NoAdminRequired]
	public function plugin(): Response
	{
		try {
			$source = __DIR__ . '/../../koreader-plugin/bookcheck.koplugin';
			if (!is_dir($source)) {
				throw new NotFoundException();
			}
			$temp = tempnam(sys_get_temp_dir(), 'bkc-koplugin-');
			if ($temp === false) {
				throw new NotFoundException();
			}
			$zip = new \ZipArchive();
			if ($zip->open($temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
				throw new NotFoundException();
			}
			foreach (glob($source . '/*') ?: [] as $path) {
				if (is_file($path)) {
					$zip->addFile($path, 'bookcheck.koplugin/' . basename($path));
				}
			}
			$zip->close();
			return new TempFileDownloadResponse($temp, 'bookcheck.koplugin.zip', 'application/zip');
		} catch (\Throwable) {
			return new DataResponse(['ok' => false, 'error' => 'not_found'], Http::STATUS_NOT_FOUND);
		}
	}

	private function pluginVersion(): string
	{
		return '1.0.0';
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
			$this->logger->error('BookCheck KOReader API failed', ['exception' => $e]);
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
