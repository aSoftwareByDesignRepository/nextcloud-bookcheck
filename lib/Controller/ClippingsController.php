<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\ClippingsImportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-08: Kindle `My Clippings.txt` preview/commit for web and companion.
 * Server-side parsing only; clipping text is never logged or echoed back
 * beyond the matched preview counts.
 */
class ClippingsController extends Controller
{
	public function __construct(
		IRequest $request,
		private ClippingsImportService $clippings,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'clippings', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function preview(): DataResponse
	{
		return $this->wrap(function () {
			$content = $this->readContent();
			return $this->clippings->preview($this->uid(), $content);
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'clippings', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function commit(): DataResponse
	{
		return $this->wrap(function () {
			$content = $this->readContent();
			$assignments = $this->request->getParam('assignments', []);
			if (is_string($assignments) && $assignments !== '') {
				$assignments = json_decode($assignments, true) ?: [];
			}
			if (!is_array($assignments)) {
				throw new ValidationException('Invalid assignments.', ['assignments' => 'invalid']);
			}
			$clean = [];
			foreach ($assignments as $key => $bookId) {
				if (is_string($key) && is_numeric($bookId)) {
					$clean[$key] = (int)$bookId;
				}
			}
			$reimportDeleted = ScalarValue::string($this->request->getParam('reimportDeleted', '0')) === '1';
			return ['report' => $this->clippings->commit($this->uid(), $content, $clean, $reimportDeleted)];
		});
	}

	private function readContent(): string
	{
		$content = $this->request->getParam('content');
		if (is_string($content) && $content !== '') {
			return $content;
		}

		$upload = $this->request->getUploadedFile('file');
		if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
			throw new ValidationException('Choose a My Clippings.txt file or paste its text.', ['file' => 'missing']);
		}
		$tmp = (string)($upload['tmp_name'] ?? '');
		try {
			if ($tmp === '' || !is_uploaded_file($tmp)) {
				throw new ValidationException('The upload could not be read. Try again.', ['file' => 'invalid']);
			}
			$size = (int)filesize($tmp);
			if ($size > ClippingsImportService::MAX_BYTES) {
				throw new ValidationException('This clippings file is too large (limit 10 MB).', ['file' => 'too_large']);
			}
			$data = file_get_contents($tmp, false, null, 0, ClippingsImportService::MAX_BYTES + 1);
			if (!is_string($data) || strlen($data) > ClippingsImportService::MAX_BYTES) {
				throw new ValidationException('This clippings file is too large (limit 10 MB).', ['file' => 'too_large']);
			}
			return $data;
		} finally {
			// The temp upload is deleted after processing, always.
			if ($tmp !== '' && is_file($tmp)) {
				@unlink($tmp);
			}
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
			$this->logger->error('BookCheck clippings import failed', ['exception' => $e]);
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
