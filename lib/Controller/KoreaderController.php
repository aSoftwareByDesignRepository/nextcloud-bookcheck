<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KoreaderService;
use OCA\BookCheck\Service\StreamResponseFactory;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;

/**
 * FM-13: KOReader sync endpoints under /koreader/sync/...
 *
 * Auth is HTTP Basic `nextcloud-uid:device-credential` (or a Nextcloud app
 * password session). Credentials are validated against hashed device rows;
 * every failure returns the same 401 without saying which check failed.
 */
class KoreaderController extends Controller
{
	public function __construct(
		IRequest $request,
		private KoreaderService $koreader,
		private BookService $books,
		private IntegrationPermissionService $permissions,
		private FileAccessService $files,
		private StreamResponseFactory $streams,
		private IUserManager $users,
		private IUserSession $userSession,
		private ILimiter $limiter,
		private IURLGenerator $urlGenerator,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader-auth', userLimit: 60, ipLimit: 120)]
	public function authCheck(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		return new JSONResponse(['authorized' => true, 'username' => $who['user_id'], 'device' => $who['name'] ?? null]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function putProgress(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		$payload = $this->body();
		try {
			return new JSONResponse($this->koreader->pushProgress((string)$who['user_id'], $who, $payload));
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (ValidationException $e) {
			return $this->invalid($e);
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function getProgress(string $document): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->pullProgress((string)$who['user_id'], $document));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function postEvents(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->postEvents((string)$who['user_id'], $who, $this->body()));
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (ValidationException $e) {
			return $this->invalid($e);
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function getState(string $document): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->getState((string)$who['user_id'], $document));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function postState(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->postState((string)$who['user_id'], $who, $this->body()));
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (ValidationException $e) {
			return $this->invalid($e);
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function getHighlights(string $document): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse(['highlights' => $this->koreader->listHighlights((string)$who['user_id'], $document)]);
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 120, ipLimit: 240)]
	public function postHighlights(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->pushHighlights((string)$who['user_id'], $who, $this->body()));
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (ValidationException $e) {
			return $this->invalid($e);
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 120, ipLimit: 240)]
	public function deleteHighlight(string $document, string $uuid): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse($this->koreader->deleteHighlight((string)$who['user_id'], $who, $document, $uuid));
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 240, ipLimit: 480)]
	public function pending(string $document): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		try {
			return new JSONResponse(['pending' => $this->koreader->pendingDeletes((string)$who['user_id'], $who, $document)]);
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader-write', userLimit: 120, ipLimit: 240)]
	public function ackPending(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		$body = $this->body();
		$uuids = is_array($body['uuids'] ?? null) ? array_values(array_filter($body['uuids'], 'is_string')) : [];
		return new JSONResponse(['acked' => $this->koreader->ackPending((string)$who['user_id'], $who, $uuids)]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader', userLimit: 120, ipLimit: 240)]
	public function catalog(): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		$books = $this->koreader->catalog((string)$who['user_id']);
		foreach ($books as &$book) {
			$book['downloadUrl'] = $this->urlGenerator->linkToRouteAbsolute('bookcheck.koreader.download', ['bookId' => $book['bookId']]);
		}
		return new JSONResponse(['books' => $books]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[Throttle(bucket: 'koreader-download', userLimit: 60, ipLimit: 120)]
	public function download(int $bookId): Response
	{
		$who = $this->authorize();
		if ($who === null) {
			return $this->unauthorized();
		}
		$userId = (string)$who['user_id'];
		try {
			$bookRow = $this->books->getBook($userId, $bookId);
			$file = $this->files->resolveReadableFile($userId, (int)$bookRow['fileId'], true);
			// AC-13-7/AC-21-2: a read-along EPUB is rebuilt audio-free for the
			// device. If the rebuild fails the error is reported instead of
			// silently transferring the embedded audio.
			$readAlong = $this->files->withLocalCopy($file, static function (string $path): bool {
				$zip = new \ZipArchive();
				if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
					return false;
				}
				$entries = [];
				for ($i = 0; $i < $zip->numFiles; $i++) {
					$name = $zip->getNameIndex($i);
					if (is_string($name)) {
						$entries[] = $name;
					}
				}
				$zip->close();
				return \OCA\BookCheck\Util\ReadAlongDetector::isReadAlong($entries);
			}, 536870912);
			$temp = null;
			$filename = 'book.epub';
			if ($readAlong) {
				$temp = tempnam(sys_get_temp_dir(), 'bkc-kr-');
				if ($temp === false) {
					return $this->notFound();
				}
				@chmod($temp, 0600);
				$rebuilt = $this->files->withLocalCopy($file, function (string $source) use ($temp): array {
					return (new \OCA\BookCheck\Service\KepubConverter())->createAudioFreeCopy($source, $temp);
				}, 536870912);
				if (!$rebuilt['ok']) {
					@unlink($temp);
					return new JSONResponse(['success' => false, 'error' => 'readalong_rebuild_failed'], Http::STATUS_UNPROCESSABLE_ENTITY);
				}
				$hash = (string)md5_file($temp);
				$this->koreader->recordDownload($userId, $who, $bookId, $file, $hash);
				$this->koreader->touchDevice((int)($who['id'] ?? 0), null, true);
				return new \OCA\BookCheck\Service\TempFileDownloadResponse($temp, $filename, 'application/epub+zip');
			}
			// Record the exact content hash the device will compute, so its
			// later progress uploads match this book deterministically.
			$hash = $this->files->withLocalCopy($file, static fn(string $path): string => (string)md5_file($path), 536870912);
			$this->koreader->recordDownload($userId, $who, $bookId, $file, $hash);
			$this->koreader->touchDevice((int)($who['id'] ?? 0), null, true);
		} catch (NotFoundException) {
			return $this->notFound();
		}
		return $this->streams->createFromFile(
			$file,
			$this->request->getHeader('Range') ?: null,
			$this->request->getHeader('If-None-Match') ?: null,
			$this->request->getHeader('If-Range') ?: null,
		);
	}

	/**
	 * Resolve Basic credentials to a device row, or accept an existing
	 * app-password session (device id 0).
	 *
	 * @return array<string,mixed>|null
	 */
	private function authorize(): ?array
	{
		$header = (string)($this->request->getHeader('Authorization') ?: '');
		$user = '';
		$credential = '';
		if (stripos($header, 'Basic ') === 0) {
			$decoded = base64_decode(trim(substr($header, 6)), true);
			if (is_string($decoded) && str_contains($decoded, ':')) {
				[$user, $credential] = explode(':', $decoded, 2);
			}
		}
		if ($user === '') {
			$user = (string)($this->request->getHeader('X-Auth-User') ?: '');
			$credential = (string)($this->request->getHeader('X-Auth-Token') ?: '');
		}
		if ($user !== '' && $credential !== '') {
			$device = $this->koreader->authenticate($user, $credential);
			if ($device === null) {
				return null;
			}
			$ncUser = $this->users->get($user);
			if ($ncUser === null || !$ncUser->isEnabled()) {
				return null;
			}
			$this->limiter->registerAnonRequest(
				'bookcheck:koreader:credential:' . substr(hash('sha256', $credential), 0, 16),
				240,
				60,
				$this->request->getRemoteAddress(),
			);
			$this->koreader->touchDevice((int)$device['id']);
			return $device;
		}
		$sessionUser = $this->userSession->getUser();
		if ($sessionUser !== null) {
			$uid = $sessionUser->getUID();
			if (!$this->permissions->isAllowed($uid, IntegrationPermissionService::KOREADER)) {
				return null;
			}
			if (!(bool)$this->koreader->prefs($uid)['syncEnabled']) {
				return null;
			}
			return ['id' => 0, 'user_id' => $uid, 'name' => 'App password', 'last_sync_at' => null];
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function body(): array
	{
		$params = $this->request->getParams();
		unset($params['_route'], $params['_method']);
		return $params;
	}

	private function unauthorized(): JSONResponse
	{
		$response = new JSONResponse([
			'success' => false,
			'error' => 'UNAUTHORIZED',
			'message' => 'Not authorized.',
		], Http::STATUS_UNAUTHORIZED);
		$response->addHeader('WWW-Authenticate', 'Basic realm="BookCheck KOReader"');
		return $response;
	}

	private function notFound(): JSONResponse
	{
		return new JSONResponse([
			'success' => false,
			'error' => 'NOT_FOUND',
			'message' => 'Not found.',
		], Http::STATUS_NOT_FOUND);
	}

	private function invalid(ValidationException $exception): JSONResponse
	{
		return new JSONResponse([
			'success' => false,
			'error' => 'validation_error',
			'message' => $exception->getMessage(),
			'fields' => (object)$exception->getFields(),
		], Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
