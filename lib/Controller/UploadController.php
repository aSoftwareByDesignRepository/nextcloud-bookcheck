<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\UploadService;
use OCA\BookCheck\Support\ScalarValue;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Uploads books from the user's device into their own Nextcloud Files folder.
 * One file per request so failures are per file and nothing is buffered whole.
 */
class UploadController extends Controller
{
	public function __construct(
		IRequest $request,
		private UploadService $uploads,
		private \OCA\BookCheck\Service\DockService $docks,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'book-upload', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function create(): DataResponse
	{
		try {
			$uid = (string)($this->userId ?? '');
			if ($uid === '') {
				throw new NotFoundException();
			}
			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload)) {
				throw new ValidationException('Choose a file first.', ['file' => 'missing']);
			}
			$dockId = ScalarValue::int($this->request->getParam('dockId'));
			if ($dockId !== null && $dockId > 0) {
				// Review in dock first: the file lands in the dock folder and is
				// evaluated there; the library is not touched until it is filed.
				return new DataResponse(['ok' => true, 'dock' => $this->docks->receiveUpload($uid, $dockId, $upload)]);
			}
			$destination = ScalarValue::int($this->request->getParam('destinationFileId'));
			if ($destination === null || $destination < 1) {
				throw new ValidationException('Choose a destination folder first.', ['destinationFileId' => 'required']);
			}
			$relativePath = ScalarValue::string($this->request->getParam('relativePath', ''));
			return new DataResponse(['ok' => true, 'upload' => $this->uploads->upload($uid, $destination, $upload, $relativePath)]);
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
			$this->logger->error('BookCheck upload failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'The upload failed. Nothing was changed. Try again.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
