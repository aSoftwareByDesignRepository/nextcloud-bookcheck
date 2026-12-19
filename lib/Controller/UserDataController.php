<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\TempFileDownloadResponse;
use OCA\BookCheck\Service\UserDataService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-25: per-user export and erasure. Erasure is destructive and requires
 * an explicit confirmation token; Files are never touched.
 */
class UserDataController extends Controller
{
	public function __construct(
		IRequest $request,
		private UserDataService $userData,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'user-export', userLimit: 5, userPeriod: 60, ipLimit: 10, ipPeriod: 60)]
	public function export(): Http\Response
	{
		try {
			$export = $this->userData->export($this->uid());
			return new TempFileDownloadResponse($export['path'], $export['filename'], 'application/zip');
		} catch (NotFoundException) {
			return new DataResponse(['ok' => false, 'error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck export failed', ['exception' => $e]);
			return new DataResponse(['ok' => false, 'error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'user-erase', userLimit: 3, userPeriod: 300, ipLimit: 6, ipPeriod: 300)]
	public function erase(): DataResponse
	{
		try {
			$confirm = ScalarValue::string($this->request->getParam('confirm', ''));
			if ($confirm !== 'ERASE') {
				throw new ValidationException('Type ERASE to confirm. Your book files stay in Nextcloud Files.', ['confirm' => 'required']);
			}
			$counts = $this->userData->erase($this->uid());
			return new DataResponse(['ok' => true, 'erased' => $counts]);
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse(['ok' => false, 'error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck erasure failed', ['exception' => $e]);
			return new DataResponse(['ok' => false, 'error' => 'server_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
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
