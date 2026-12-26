<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Capabilities;
use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\AnnotationService;
use OCA\BookCheck\Service\AppRoleCatalog;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ConversionService;
use OCA\BookCheck\Service\CoverOverrideService;
use OCA\BookCheck\Service\DuplicateService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\LibraryService;
use OCA\BookCheck\Service\MetadataExtractionService;
use OCA\BookCheck\Service\PreferenceService;
use OCA\BookCheck\Service\ProgressService;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Service\StreamResponseFactory;
use OCA\BookCheck\Service\WorkService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCA\BookCheck\Support\ScalarValue;

class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		private LibraryService $libraries,
		private BookService $books,
		private ProgressService $progress,
		private AnnotationService $annotations,
		private AccessControlService $access,
		private SettingsService $settings,
		private AuditService $audit,
		private FileAccessService $files,
		private MetadataExtractionService $metadata,
		private StreamResponseFactory $streamFactory,
		private ConversionService $conversions,
		private WorkService $works,
		private DuplicateService $duplicates,
		private CoverOverrideService $coverOverrides,
		private PreferenceService $preferences,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function listWorks(): DataResponse {
		return $this->wrap(fn() => ['works' => $this->works->listWorks($this->uid(), 100)]);
	}

	#[NoAdminRequired]
	public function bootstrap(): DataResponse {
		$uid = (string)($this->userId ?? '');
		return new DataResponse([
			'ok' => true,
			'user' => ['id' => $uid, 'role' => $this->access->effectiveRole($uid), 'isAppAdmin' => $this->isAdmin()],
			'server' => ['appVersion' => $this->appVersion()],
			'capabilities' => $this->capabilities(),
		]);
	}

	/** @return array<string,mixed> */
	private function capabilities(): array {
		return [
			'formats' => ['epub', 'kepub', 'mobi', 'azw3', 'azw', 'fb2', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7'],
			'readerFormats' => Capabilities::readerFormats(),
			'maxUploadMb' => 4096,
			'opdsEnabled' => $this->settings->getBool('opds_enabled', false),
			'collectionSharingEnabled' => $this->settings->getBool('collection_sharing_enabled', false),
			'agentEnabled' => false,
			'aiEnabled' => false,
			'ttsEnabled' => false,
			'conversion' => ['enabled' => false, 'builtinKepub' => true, 'backendAvailable' => false, 'targets' => ['kepub']],
		];
	}

	private function appVersion(): string {
		return (string)\OCP\Server::get(\OCP\App\IAppManager::class)->getAppVersion(Application::APP_ID);
	}

	#[NoAdminRequired]
	public function listLibraries(): DataResponse {
		return $this->wrap(fn() => ['libraries' => $this->libraries->listLibraries($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'library-write', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function createLibrary(): DataResponse {
		return $this->wrap(function () {
			$rootFileId = $this->intParam('rootFileId');
			$name = ScalarValue::string($this->request->getParam('name', ''));
			$lib = $this->libraries->createLibrary($this->uid(), $rootFileId, $name);
			// initial scan (bounded)
			$scan = $this->libraries->scanLibrary($this->uid(), (int)$lib['id'], 200);
			return ['library' => $lib, 'scan' => $scan];
		});
	}

	#[NoAdminRequired]
	public function deleteLibrary(int $libraryId): DataResponse {
		return $this->wrap(function () use ($libraryId) {
			$this->libraries->deleteLibrary($this->uid(), $libraryId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'scan', userLimit: 6, userPeriod: 60, ipLimit: 12, ipPeriod: 60)]
	public function scanLibrary(int $libraryId): DataResponse {
		return $this->wrap(function () use ($libraryId) {
			$scan = $this->libraries->scanLibrary($this->uid(), $libraryId, 200);
			return ['scan' => $scan];
		});
	}

	#[NoAdminRequired]
	public function listBooks(): DataResponse {
		return $this->wrap(function () {
			$libraryId = $this->optionalIntParam('libraryId');
			$q = ScalarValue::string($this->request->getParam('q', ''));
			$limit = $this->optionalIntParam('limit') ?? 100;
			$offset = $this->optionalIntParam('offset') ?? 0;
			$showHidden = $this->request->getParam('showHidden') === '1' || $this->request->getParam('showHidden') === true;
			$attention = $this->request->getParam('attention') === '1' || $this->request->getParam('attention') === true;
			return ['books' => $this->books->listBooks($this->uid(), $libraryId, $q, $limit, $offset, $showHidden, $attention, $this->facetParams())];
		});
	}

	#[NoAdminRequired]
	public function facets(): DataResponse {
		return $this->wrap(fn() => ['facets' => $this->books->facets($this->uid())]);
	}

	/** @return array{author?:string,format?:string,status?:string,series?:string} */
	private function facetParams(): array {
		$out = [];
		foreach (['author', 'format', 'status', 'series'] as $key) {
			$value = \OCA\BookCheck\Support\ScalarValue::string($this->request->getParam($key));
			$value = trim(mb_substr($value, 0, 255));
			if ($value !== '') {
				$out[$key] = $value;
			}
		}
		return $out;
	}

	#[NoAdminRequired]
	public function duplicates(): DataResponse {
		return $this->wrap(fn() => ['groups' => $this->duplicates->groups($this->uid())]);
	}

	#[NoAdminRequired]
	public function getBook(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$book = $this->books->getBook($this->uid(), $bookId);
			$book['customCover'] = $this->coverOverrides->has($this->uid(), $bookId);
			return ['book' => $book];
		});
	}

	#[NoAdminRequired]
	public function driveSegments(): DataResponse {
		return $this->wrap(function () {
			$segments = [];
			foreach ($this->books->listBooks($this->uid(), null, '', 100, 0) as $book) {
				$segments[] = [
					'segment_id' => 'bkc-book-' . (int)$book['id'],
					'kind' => 'book',
					'title' => (string)($book['title'] ?? ''),
				];
			}
			return ['segments' => $segments];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired] // read-only, authority re-resolved per request; consumed by <iframe>/<a> without a token
	public function stream(int $bookId): Http\Response {
		try {
			[$book, $file] = $this->books->resolveReadableBookFile($this->uid(), $bookId);
			$response = $this->streamFactory->createFromFile(
				$file,
				$this->request->getHeader('Range') !== '' ? $this->request->getHeader('Range') : null,
				$this->request->getHeader('If-None-Match') !== '' ? $this->request->getHeader('If-None-Match') : null,
				$this->request->getHeader('If-Range') !== '' ? $this->request->getHeader('If-Range') : null,
			);
			$response->addHeader('Content-Disposition', 'inline; filename*=UTF-8\'\'' . rawurlencode($this->safeFilename($file->getName(), 'book')));
			return $response;
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (\Throwable) {
			return $this->notFound(); // never leak existence details
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired] // read-only image consumed by <img>; access re-resolved per request
	public function cover(int $bookId): Http\Response {
		try {
			$book = $this->books->getBook($this->uid(), $bookId);
			$file = $this->files->resolveReadableFile($this->uid(), (int)$book['fileId'], true);
			$override = $this->coverOverrides->get($this->uid(), $bookId);
			if ($override !== null) {
				return new DataDisplayResponse($override['bytes'], Http::STATUS_OK, [
					'Content-Type' => $override['mime'],
					'Cache-Control' => 'private, max-age=60',
					'X-Content-Type-Options' => 'nosniff',
				]);
			}
			$cover = $this->metadata->coverFor($this->uid(), $file, (string)$book['format']);
			if ($cover === null) {
				// Own book without an extractable cover: a neutral placeholder
				// keeps the grid consistent and the console 404-free. Foreign or
				// inaccessible ids still collapse to the uniform 404 above.
				return new DataDisplayResponse($this->placeholderCover(), Http::STATUS_OK, [
					'Content-Type' => 'image/svg+xml',
					'Cache-Control' => 'private, max-age=300',
					'X-Content-Type-Options' => 'nosniff',
				]);
			}
			$response = new DataDisplayResponse($cover['bytes'], Http::STATUS_OK, [
				'Content-Type' => $cover['mime'],
				'Cache-Control' => 'private, max-age=300',
				'X-Content-Type-Options' => 'nosniff',
			]);
			return $response;
		} catch (NotFoundException) {
			return $this->notFound();
		} catch (\Throwable) {
			return $this->notFound();
		}
	}

	private function placeholderCover(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="450" viewBox="0 0 300 450" role="img" aria-label="">'
			. '<rect width="300" height="450" rx="14" fill="rgba(127,127,127,0.10)"/>'
			. '<g fill="none" stroke="rgba(127,127,127,0.55)" stroke-width="9" stroke-linecap="round" stroke-linejoin="round">'
			. '<path d="M96 340V130a10 10 0 0 1 10-10h98v220H106a10 10 0 0 1-10-10Z"/>'
			. '<path d="M96 300h108"/>'
			. '<path d="M126 164h50M126 194h50M126 224h34"/>'
			. '</g></svg>';
	}

	private function safeFilename(string $name, string $fallback): string {		$name = str_replace(["\r", "\n", "\0", '"', '\\'], '', $name);
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		if ($name === '' || $name === '.' || $name === '..') {
			return $fallback;
		}
		return mb_substr($name, 0, 200);
	}

	/**
	 * Set a custom cover from an image already in the user's Files.
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'cover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function setCover(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$this->books->getBook($this->uid(), $bookId);
			$fileId = $this->intParam('fileId');
			$file = $this->files->resolveReadableNodeFile($this->uid(), $fileId);
			$mime = strtolower((string)$file->getMimeType());
			if (CoverOverrideService::extensionForMime($mime) === null) {
				throw new ValidationException('Choose an image file (JPEG, PNG, WebP or GIF).', ['fileId' => 'not_an_image']);
			}
			if ((int)$file->getSize() > CoverOverrideService::MAX_BYTES) {
				throw new ValidationException('The image is too large (maximum 5 MB).', ['fileId' => 'too_large']);
			}
			$handle = $file->fopen('rb');
			$bytes = stream_get_contents($handle, CoverOverrideService::MAX_BYTES + 1);
			fclose($handle);
			if (!is_string($bytes) || $bytes === '' || strlen($bytes) > CoverOverrideService::MAX_BYTES) {
				throw new ValidationException('The image could not be read.', ['fileId' => 'invalid']);
			}
			$detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
			if (CoverOverrideService::extensionForMime($detected) === null) {
				throw new ValidationException('Choose an image file (JPEG, PNG, WebP or GIF).', ['fileId' => 'not_an_image']);
			}
			$this->coverOverrides->set($this->uid(), $bookId, $bytes, $detected);
			$this->audit->log($this->uid(), 'book.cover_updated', 'book', (string)$bookId, []);
			return ['customCover' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'cover-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function deleteCover(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$this->books->getBook($this->uid(), $bookId);
			$this->coverOverrides->delete($this->uid(), $bookId);
			$this->audit->log($this->uid(), 'book.cover_reset', 'book', (string)$bookId, []);
			return ['customCover' => false];
		});
	}

	#[NoAdminRequired]
	public function getProgress(int $bookId): DataResponse {
		return $this->wrap(fn() => ['progress' => $this->progress->getProgress($this->uid(), $bookId)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'progress-write', userLimit: 300, userPeriod: 60, ipLimit: 600, ipPeriod: 60)]
	public function saveProgress(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$locator = $this->request->getParam('locator');
			if (!is_array($locator)) $locator = [];
			$percentRaw = $this->request->getParam('percent');
			$percent = is_numeric($percentRaw) ? (float)$percentRaw : null;
			$status = ScalarValue::string($this->request->getParam('status', 'reading'));
			$client = ScalarValue::string($this->request->getParam('client', 'web'));
			$baseVersion = $this->optionalIntParam('baseVersion');
			$manual = $this->request->getParam('manual') === '1' || $this->request->getParam('manual') === true;
			$idempotencyKey = $this->request->getParam('idempotencyKey');
			$idempotencyKey = is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null;
			$progress = $this->progress->saveProgress($this->uid(), $bookId, $locator, $percent, $status, $client, $baseVersion, $manual, $idempotencyKey);
			return ['progress' => $progress];
		});
	}

	/**
	 * FM-07 sync delta. At-least-once: rows may repeat across pages, never skip.
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'sync-read', userLimit: 120, userPeriod: 60, ipLimit: 240, ipPeriod: 60)]
	public function sync(): DataResponse {
		return $this->wrap(function () {
			$cursor = $this->request->getParam('cursor');
			$limitRaw = $this->request->getParam('limit');
			$limit = is_numeric($limitRaw) ? (int)$limitRaw : 500;
			return $this->progress->syncDelta($this->uid(), is_string($cursor) ? $cursor : null, $limit);
		});
	}

	/**
	 * FM-07 own-progress export (JSON, round-trips through the import route).
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'data-export', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function exportProgress(): Http\Response {
		try {
			$payload = $this->progress->exportProgress($this->uid());
			return new DataDownloadResponse(
				(string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
				'bookcheck-progress-' . date('Ymd-His') . '.json',
				'application/json',
			);
		} catch (NotFoundException) {
			return $this->notFound();
		}
	}

	/**
	 * FM-07 progress import. Accepts a JSON body or `payload` form field from
	 * a BookCheck export; newer server state is never overwritten.
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'data-import', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function importProgress(): DataResponse {
		return $this->wrap(function () {
			$payload = $this->request->getParam('payload');
			if (is_string($payload) && $payload !== '') {
				$payload = json_decode($payload, true);
			}
			if (!is_array($payload)) {
				$raw = file_get_contents('php://input');
				$payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
			}
			if (!is_array($payload)) {
				throw new ValidationException('Send a BookCheck progress export as JSON.', ['payload' => 'invalid']);
			}
			return $this->progress->importProgress($this->uid(), $payload);
		});
	}

	#[NoAdminRequired]
	public function listAnnotations(int $bookId): DataResponse {
		return $this->wrap(fn() => ['annotations' => $this->annotations->listForBook($this->uid(), $bookId)]);
	}

	#[NoAdminRequired]
	public function listAllAnnotations(): DataResponse {
		return $this->wrap(fn() => ['annotations' => $this->annotations->listAll($this->uid(), 200)]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'annotation-write', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function createAnnotation(int $bookId): DataResponse {		return $this->wrap(function () use ($bookId) {
			$kind = ScalarValue::string($this->request->getParam('kind', 'highlight'));
			$color = $this->request->getParam('color');
			$color = is_string($color) && $color !== '' ? $color : null;
			$locator = $this->request->getParam('locator');
			if (!is_array($locator)) $locator = [];
			$quote = $this->request->getParam('quote');
			$note = $this->request->getParam('note');
			$source = ScalarValue::string($this->request->getParam('source', 'web'));
			$ann = $this->annotations->create($this->uid(), $bookId, $kind, $color, $locator, is_string($quote) ? $quote : null, is_string($note) ? $note : null, $source);
			return ['annotation' => $ann];
		});
	}

	/**
	 * FM-08 / AC-08-2: offline queue batch with per-item idempotency.
	 */
	#[NoAdminRequired]
	#[Throttle(bucket: 'annotation-write', userLimit: 60, userPeriod: 60, ipLimit: 120, ipPeriod: 60)]
	public function batchAnnotations(int $bookId): DataResponse {
		return $this->wrap(function () use ($bookId) {
			$items = $this->request->getParam('items');
			if (!is_array($items)) {
				throw new ValidationException('Send a list of annotation changes.', ['items' => 'invalid']);
			}
			return $this->annotations->batch($this->uid(), $bookId, $items);
		});
	}

	#[NoAdminRequired]
	public function deleteAnnotation(int $annotationId): DataResponse {
		return $this->wrap(function () use ($annotationId) {
			$this->annotations->delete($this->uid(), $annotationId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'annotation-export', userLimit: 10, userPeriod: 60, ipLimit: 20, ipPeriod: 60)]
	public function exportAnnotations(int $bookId): Http\Response {
		try {
			$format = ScalarValue::string($this->request->getParam('format', 'md'));
			$export = $this->annotations->export($this->uid(), $bookId, $format);
			return new DataDownloadResponse($export['body'], $export['filename'], $export['contentType']);
		} catch (NotFoundException $e) {
			return $this->notFound();
		} catch (\Throwable $e) {
			return $this->notFound();
		}
	}

	#[NoAdminRequired]
	public function search(): DataResponse {
		return $this->wrap(function () {
			$q = ScalarValue::string($this->request->getParam('q', ''));
			return ['books' => $this->books->listBooks($this->uid(), null, $q, 50, 0)];
		});
	}

	#[NoAdminRequired]
	public function getAccessDoor(): DataResponse {
		$this->assertAdmin();
		$access = [
			'mode' => $this->settings->getAccessMode(),
			'allowedGroupIds' => $this->settings->getAccessAllowedGroupIds(),
			'allowedUserIds' => $this->settings->getAccessAllowedUserIds(),
			'roleCatalog' => AppRoleCatalog::ALL,
		];
		foreach (AppRoleCatalog::ASSIGNABLE as $role => $spec) {
			$access[$spec['apiField']] = $this->settings->{$spec['settingsGetter']}();
		}
		return new DataResponse(['ok' => true, 'access' => $access]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'admin-write', userLimit: 30, userPeriod: 60, ipLimit: 60, ipPeriod: 60)]
	public function saveAccessDoor(): DataResponse {
		$this->assertAdmin();
		try {
			$mode = ScalarValue::string($this->request->getParam('mode', $this->settings->getAccessMode()));
			$groups = $this->stringListParam('allowedGroupIds');
			$users = $this->stringListParam('allowedUserIds');
			$this->validateUsersExist($users);
			$this->validateGroupsExist($groups);

			$before = [];
			$after = [];
			foreach (AppRoleCatalog::ASSIGNABLE as $role => $spec) {
				$before[$role] = $this->settings->{$spec['settingsGetter']}();
				// Absent key preserves the saved roster; an explicit list replaces it.
				$after[$role] = $this->request->getParam($spec['apiField']) !== null
					? $this->stringListParam($spec['apiField'])
					: $before[$role];
				$this->validateUsersExist($after[$role]);
			}

			$this->settings->setAccessMode($mode);
			$this->settings->setAccessAllowedGroupIds($groups);
			$this->settings->setAccessAllowedUserIds($users);
			foreach ($after as $role => $ids) {
				$spec = AppRoleCatalog::ASSIGNABLE[$role];
				$this->settings->{$spec['settingsSetter']}($ids);
				$added = array_values(array_diff($ids, $before[$role]));
				$removed = array_values(array_diff($before[$role], $ids));
				if ($added !== [] || $removed !== []) {
					// AC-01-5: actor + timestamp (audit row) + target + change.
					$this->audit->log($this->userId, 'access.role_changed', 'role', $role, [
						'added' => $added,
						'removed' => $removed,
					]);
				}
			}
			$this->audit->log($this->userId, 'access_door.updated', 'settings', 'access', [
				'mode' => $this->settings->getAccessMode(),
				'groups' => count($groups),
				'users' => count($users),
				'managers' => count($after[AppRoleCatalog::LIBRARY_MANAGER] ?? []),
				'admins' => count($after[AppRoleCatalog::APP_ADMIN] ?? []),
			]);
			return $this->getAccessDoor();
		} catch (ValidationException $e) {
			return $this->validationError($e);
		}
	}

	#[NoAdminRequired]
	public function searchDirectoryUsers(): DataResponse {
		$this->assertAdmin();
		$q = trim(ScalarValue::string($this->request->getParam('q', '')));
		$limit = 25;
		$users = $this->userManager->searchDisplayName($q, $limit);
		$out = [];
		foreach ($users as $user) {
			$out[] = ['id' => $user->getUID(), 'label' => $user->getDisplayName() ?: $user->getUID()];
		}
		return new DataResponse(['ok' => true, 'users' => $out]);
	}

	#[NoAdminRequired]
	public function searchDirectoryGroups(): DataResponse {
		$this->assertAdmin();
		$q = trim(ScalarValue::string($this->request->getParam('q', '')));
		$groups = $this->groupManager->search($q, 25);
		$out = [];
		foreach ($groups as $group) {
			$out[] = ['id' => $group->getGID(), 'label' => $group->getDisplayName() ?: $group->getGID()];
		}
		return new DataResponse(['ok' => true, 'groups' => $out]);
	}

	#[NoAdminRequired]
	public function getSettings(string $section): DataResponse {
		$this->assertAdmin();
		return new DataResponse(['ok' => true, 'section' => $section, 'settings' => (object)$this->readSettings($section)]);
	}

	#[NoAdminRequired]
	public function saveSettings(string $section): DataResponse {
		$this->assertAdmin();
		try {
			$saved = $this->writeSettings($section);
		} catch (ValidationException $e) {
			return $this->validationError($e);
		}
		$this->audit->log($this->userId, 'settings.updated', 'settings', $section, ['keys' => array_keys($saved)]);
		return new DataResponse(['ok' => true, 'section' => $section, 'settings' => (object)$saved]);
	}

	/**
	 * Per-section allowlist: unknown sections return an empty object and
	 * reject writes, so a typo can never mutate unrelated config.
	 *
	 * @return array<string,mixed>
	 */
	private function readSettings(string $section): array {
		return match ($section) {
			'opds' => [
				'opds_enabled' => $this->settings->getBool('opds_enabled', false),
			],
			'sharing' => [
				'collection_sharing_enabled' => $this->settings->getBool('collection_sharing_enabled', false),
			],
			'reading' => [
				'reading_threshold_percent' => (int)$this->settings->getString('reading_threshold_percent', '1'),
				'finished_threshold_percent' => (int)$this->settings->getString('finished_threshold_percent', '95'),
			],
			'ai' => [
				'ai_enabled' => $this->settings->getBool('ai_enabled', false),
				'ai_monthly_budget_milli' => (int)$this->settings->getString('ai_monthly_budget_milli', '1000'),
				'ai_reader_allowance_milli' => (int)$this->settings->getString('ai_reader_allowance_milli', '250'),
				'ai_cost_per_1k_milli' => (int)$this->settings->getString('ai_cost_per_1k_milli', '2'),
			],
			'conversion' => [
				'conversion_enabled' => $this->settings->getBool('conversion_enabled', false),
				'converter_binary_path' => $this->settings->getString('converter_binary_path', ''),
				'comic_extractor_path' => $this->settings->getString('comic_extractor_path', ''),
				'conversion_engine_version' => $this->settings->getString('conversion_engine_version', ''),
				'conversion_timeout_seconds' => (int)$this->settings->getString('conversion_timeout_seconds', '300'),
				'conversion_max_source_mb' => (int)$this->settings->getString('conversion_max_source_mb', '200'),
				'conversion_cache_gb' => (int)$this->settings->getString('conversion_cache_gb', '5'),
			],
			default => [],
		};
	}

	/** @return array<string,mixed> */
	private function writeSettings(string $section): array {
		$allowed = match ($section) {
			'opds' => ['opds_enabled' => 'bool'],
			'sharing' => ['collection_sharing_enabled' => 'bool'],
			'reading' => ['reading_threshold_percent' => 'percent', 'finished_threshold_percent' => 'percent'],
			'ai' => [
				'ai_enabled' => 'bool',
				'ai_monthly_budget_milli' => 'range:0:1000000',
				'ai_reader_allowance_milli' => 'range:0:1000000',
				'ai_cost_per_1k_milli' => 'range:1:1000',
			],
			'conversion' => [
				'conversion_enabled' => 'bool',
				'converter_binary_path' => 'path',
				'comic_extractor_path' => 'path',
				'conversion_timeout_seconds' => 'range:60:600',
				'conversion_max_source_mb' => 'range:1:512',
				'conversion_cache_gb' => 'range:1:20',
			],
			default => [],
		};
		foreach (array_keys($allowed) as $key) {
			$raw = $this->request->getParam($key);
			if ($raw !== null) {
				if ($allowed[$key] === 'bool') {
					$value = $raw === true || $raw === 1 || $raw === '1' || $raw === 'true';
					$this->settings->setBool($key, $value);
				} elseif (str_starts_with((string)$allowed[$key], 'range:')) {
					[, $min, $max] = explode(':', (string)$allowed[$key]);
					if (!is_numeric($raw) || (int)$raw < (int)$min || (int)$raw > (int)$max) {
						throw new ValidationException('Enter a value between ' . $min . ' and ' . $max . '.', [$key => 'invalid']);
					}
					$this->settings->setString($key, (string)(int)$raw);
				} elseif ($allowed[$key] === 'path') {
					$path = trim((string)$raw);
					if ($path !== '' && (!str_starts_with($path, '/') || str_contains($path, "\0"))) {
						throw new ValidationException('Enter an absolute server path.', [$key => 'invalid']);
					}
					$this->settings->setString($key, $path);
				} else {
					if (!is_numeric($raw) || (int)$raw < 0 || (int)$raw > 100) {
						throw new ValidationException('Enter a value between 0 and 100.', [$key => 'invalid']);
					}
					$this->settings->setString($key, (string)(int)$raw);
				}
			}
		}
		// Checkbox last-wins: a checked box arrives as "1" after the hidden "0".
		return $this->readSettings($section);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'admin-probe', userLimit: 5, userPeriod: 60, ipLimit: 10, ipPeriod: 60)]
	public function probeConverter(): DataResponse {
		$this->assertAdmin();
		return new DataResponse(array_merge(['ok' => true], $this->conversions->probeBackend()));
	}

	#[NoAdminRequired]
	public function getReaderPrefs(): DataResponse {
		return $this->wrap(fn() => ['preferences' => $this->preferences->getReader($this->uid())]);
	}

	#[NoAdminRequired]
	public function saveReaderPrefs(): DataResponse {
		return $this->wrap(function () {
			$fields = [];
			foreach (['theme', 'fontSize', 'lineHeight', 'fontFamily', 'justify'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['preferences' => $this->preferences->saveReader($this->uid(), $fields)];
		});
	}

	private function wrap(callable $fn): DataResponse {
		try {
			$data = $fn();
			return new DataResponse(array_merge(['ok' => true], $data));
		} catch (ValidationException $e) {
			return $this->validationError($e);
		} catch (ConflictException $e) {
			return new DataResponse([
				'ok' => false,
				'error' => 'conflict',
				'message' => $e->getMessage(),
				'fields' => (object)[],
				'conflict' => $e->getPayload(),
			], Http::STATUS_CONFLICT);
		} catch (NotFoundException $e) {
			return new DataResponse($this->notFoundPayload(), Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'forbidden',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			return new DataResponse([
				'ok' => false,
				'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.',
				'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function notFound(): JSONResponse {
		return new JSONResponse($this->notFoundPayload(), Http::STATUS_NOT_FOUND);
	}

	/** @return array<string,mixed> */
	private function notFoundPayload(): array {
		return ['ok' => false, 'success' => false, 'error' => 'not_found', 'message' => 'Not found.', 'fields' => (object)[]];
	}

	private function validationError(ValidationException $e): DataResponse {
		return new DataResponse([
			'ok' => false,
			'error' => 'validation_error',
			'message' => $e->getMessage(),
			'fields' => (object)$e->getFields(),
		], Http::STATUS_BAD_REQUEST);
	}

	private function uid(): string {
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function isAdmin(): bool {
		$uid = (string)($this->userId ?? '');
		return $uid !== '' && $this->access->isAppAdmin($uid);
	}

	private function assertAdmin(): void {
		if ($this->isAdmin()) {
			return;
		}
		// AC-01-2: a Reader who tries a settings/provider mutation gets an
		// explicit 403 and no state change. ID-bearing content routes keep the
		// uniform 404 instead (no existence oracle).
		throw new ForbiddenException('BookCheck app admin access is required.');
	}

	private function intParam(string $name): int {
		$raw = $this->request->getParam($name);
		if (is_int($raw)) return $raw;
		if (is_string($raw) && preg_match('/^\d+$/', $raw)) return (int)$raw;
		throw new ValidationException('Invalid value.', [$name => 'invalid']);
	}

	private function optionalIntParam(string $name): ?int {
		$raw = $this->request->getParam($name);
		if ($raw === null || $raw === '') return null;
		if (is_int($raw)) return $raw;
		if (is_string($raw) && preg_match('/^\d+$/', $raw)) return (int)$raw;
		throw new ValidationException('Invalid value.', [$name => 'invalid']);
	}

	/** @return list<string> */
	private function stringListParam(string $name): array {
		$raw = $this->request->getParam($name);
		if (is_string($raw) && $raw !== '') {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded) ? $decoded : [$raw];
		}
		if (!is_array($raw)) return [];
		$out = [];
		foreach ($raw as $v) {
			if (is_string($v)) {
				$v = trim($v);
				if ($v !== '' && !in_array($v, $out, true)) $out[] = $v;
			}
		}
		return $out;
	}

	/** @param list<string> $uids */
	private function validateUsersExist(array $uids): void {
		foreach ($uids as $uid) {
			if (!$this->userManager->userExists($uid)) {
				throw new ValidationException('A selected user no longer exists. Please pick from the list.', ['users' => 'unknown_user']);
			}
		}
	}

	/** @param list<string> $gids */
	private function validateGroupsExist(array $gids): void {
		foreach ($gids as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				throw new ValidationException('A selected group no longer exists. Please pick from the list.', ['groups' => 'unknown_group']);
			}
		}
	}
}
