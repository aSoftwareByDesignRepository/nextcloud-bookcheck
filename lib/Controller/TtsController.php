<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\SecretUnavailableException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\TempFileDownloadResponse;
use OCA\BookCheck\Service\TtsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-21 TTS API. Synthesis is bounded, cached per user and never receives
 * annotations or account data.
 */
class TtsController extends Controller
{
	public function __construct(
		IRequest $request,
		private TtsService $tts,
		private AccessControlService $access,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function availability(): DataResponse
	{
		return $this->wrap(fn() => ['availability' => $this->tts->availability($this->uid())]);
	}

	#[NoAdminRequired]
	public function voices(): DataResponse
	{
		return $this->wrap(fn() => ['voices' => $this->tts->voices()]);
	}

	#[NoAdminRequired]
	public function preferences(): DataResponse
	{
		return $this->wrap(fn() => ['preferences' => $this->tts->userPrefs($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'tts-write', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function savePreferences(): DataResponse
	{
		return $this->wrap(fn() => ['preferences' => $this->tts->saveUserPrefs($this->uid(), $this->request->getParams())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'tts-speak', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function speak(): Response
	{
		try {
			$text = (string)$this->request->getParam('text', '');
			$voice = $this->request->getParam('voice');
			$speed = $this->request->getParam('speed');
			$bookId = $this->request->getParam('bookId');
			$result = $this->tts->speak(
				$this->uid(),
				$text,
				is_string($voice) ? $voice : null,
				is_numeric($speed) ? (float)$speed : null,
				is_numeric($bookId) ? (int)$bookId : null,
			);
			if ($result['path'] === '') {
				throw new \RuntimeException('tts_cache_write_failed');
			}
			return new TempFileDownloadResponse($result['path'], 'speech.mp3', $result['mime']);
		} catch (ValidationException $e) {
			return $this->error('validation_error', $e->getMessage(), $e->getFields(), Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (ForbiddenException $e) {
			return $this->error('forbidden', $e->getMessage(), $e->getFields(), Http::STATUS_FORBIDDEN);
		} catch (SecretUnavailableException $e) {
			return $this->error('secret_unavailable', $e->getMessage(), ['apiKey' => 'reenter'], Http::STATUS_CONFLICT);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck TTS failed', ['exception' => $e]);
			return $this->error('tts_unavailable', 'The voice could not be generated.', [], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	#[NoAdminRequired]
	public function adminSettings(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireAdmin();
			return ['settings' => $this->tts->adminSettings()];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'tts-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function saveAdminSettings(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireAdmin();
			$input = $this->request->getParams();
			unset($input['_route'], $input['_method']);
			return ['settings' => $this->tts->saveAdminSettings($this->uid(), $input, $this->access)];
		});
	}

	private function requireAdmin(): void
	{
		if (!$this->access->isAppAdmin($this->uid())) {
			throw new ForbiddenException('BookCheck app admin access is required.');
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

	private function error(string $code, string $message, array $fields, int $status): DataResponse
	{
		return new DataResponse([
			'ok' => false, 'success' => false, 'error' => $code,
			'message' => $message, 'fields' => (object)$fields,
		], $status);
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return $this->error('validation_error', $e->getMessage(), $e->getFields(), Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (ForbiddenException $e) {
			return $this->error('forbidden', $e->getMessage(), $e->getFields(), Http::STATUS_FORBIDDEN);
		} catch (NotFoundException) {
			return $this->error('not_found', 'Not found.', [], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck TTS API failed', ['exception' => $e]);
			return $this->error('server_error', 'The request could not be completed.', [], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
