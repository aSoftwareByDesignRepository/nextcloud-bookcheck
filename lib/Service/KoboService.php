<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\KoboEntitlement;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * FM-12: Kobo sync domain.
 *
 * The device is a bearer-token client: every request resolves its token to one
 * user, and every book access re-resolves the file through FileAccessService.
 * Entitlement ids are opaque, derived from owner-scoped ids, and parsed back
 * defensively; a device can never address another user's book.
 */
class KoboService
{
	public const PREF_KEY = 'kobo';
	public const CACHE_FOLDER = 'kobo';
	public const MAX_CACHE_FILES = 200;
	public const SESSION_GAP_SECONDS = 1800;
	public const MIN_SESSION_SECONDS = 10;
	private const SYNC_TOKEN_SALT = 'bookcheck-kobo-sync-v1';

	/** @var array<string,mixed> */
	public const DEFAULT_PREFS = [
		'syncEnabled' => true,
		'twoWayProgress' => true,
		'syncHighlights' => true,
		'convertKepub' => true,
		'forceHyphenation' => false,
		'markReadingThreshold' => 1.0,
		'markFinishedThreshold' => 95.0,
		'kepubLimitMb' => 50,
	];

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private FileAccessService $files,
		private MetadataExtractionService $metadata,
		private KepubConverter $kepub,
		private ProgressService $progress,
		private PreferenceService $preferences,
		private CollectionService $collections,
		private IntegrationPermissionService $permissions,
		private AuditService $audit,
		private CoverOverrideService $coverOverrides,
		private IAppData $appData,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
	) {
	}

	// ---------------------------------------------------------------- prefs

	/** @return array<string,mixed> */
	public function prefs(string $userId): array
	{
		$stored = $this->preferences->getJson($userId, self::PREF_KEY) ?? [];
		$prefs = self::DEFAULT_PREFS;
		foreach (self::DEFAULT_PREFS as $key => $default) {
			if (!array_key_exists($key, $stored)) {
				continue;
			}
			$value = $stored[$key];
			$prefs[$key] = match (true) {
				is_bool($default) => (bool)$value,
				is_int($default) => is_numeric($value) ? (int)$value : $default,
				default => is_numeric($value) ? (float)$value : $default,
			};
		}
		return $this->clampPrefs($prefs);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function savePrefs(string $userId, array $input): array
	{
		$prefs = $this->prefs($userId);
		foreach (self::DEFAULT_PREFS as $key => $default) {
			if (!array_key_exists($key, $input)) {
				continue;
			}
			$prefs[$key] = is_bool($default) ? $this->boolValue($input[$key]) : (is_numeric($input[$key]) ? (float)$input[$key] : $prefs[$key]);
		}
		$prefs = $this->clampPrefs($prefs);
		$this->preferences->saveJson($userId, self::PREF_KEY, $prefs);
		$this->audit->log($userId, 'kobo.preferences_changed', 'user', $userId, ['keys' => array_keys($input)]);
		return $prefs;
	}

	/** @param array<string,mixed> $prefs @return array<string,mixed> */
	private function clampPrefs(array $prefs): array
	{
		$prefs['markReadingThreshold'] = max(0.0, min(99.0, (float)$prefs['markReadingThreshold']));
		$prefs['markFinishedThreshold'] = max($prefs['markReadingThreshold'] + 0.5, min(100.0, (float)$prefs['markFinishedThreshold']));
		$prefs['kepubLimitMb'] = max(1, min(500, (int)$prefs['kepubLimitMb']));
		return $prefs;
	}

	private function boolValue(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return $value !== 0;
		}
		if (is_string($value)) {
			return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
		}
		return false;
	}

	// ---------------------------------------------------------- entitlements

	/**
	 * Books the user can sync: present, accessible, owned, in at least one
	 * collection the user owns with Sync to Kobo enabled, primary file
	 * EPUB/KEPUB. Everything else is skipped silently.
	 *
	 * @return array<string,array{uuid:string,book:array<string,mixed>,tagIds:list<string>,updatedAt:int}>
	 */
	public function entitledBooks(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.id AS collection_id', 'c.name AS collection_name', 'c.updated_at AS collection_updated', 'i.file_id')
			->from(Schema::COLLECTIONS, 'c')
			->innerJoin('c', Schema::COLLECTION_ITEMS, 'i', $qb->expr()->eq('i.collection_id', 'c.id'))
			->where($qb->expr()->eq('c.owner_user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('c.sync_kobo', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$out = [];
		foreach ($rows as $row) {
			$fileId = (int)$row['file_id'];
			$book = $this->books->findByFileId($userId, $fileId);
			if ($book === null || !empty($book['hidden']) || !KoboEntitlement::isDeliverable((string)$book['format'])) {
				continue;
			}
			$uuid = KoboEntitlement::idFor((int)$book['id'], (int)$book['fileId']);
			if (!isset($out[$uuid])) {
				$out[$uuid] = [
					'uuid' => $uuid,
					'book' => $book,
					'tagIds' => [],
					'updatedAt' => (int)$book['updatedAt'],
				];
			}
			$tagId = $this->tagId((int)$row['collection_id']);
			if (!in_array($tagId, $out[$uuid]['tagIds'], true)) {
				$out[$uuid]['tagIds'][] = $tagId;
			}
			$out[$uuid]['updatedAt'] = max($out[$uuid]['updatedAt'], (int)$row['collection_updated']);
		}
		return $out;
	}

	/**
	 * @param array{uuid:string,book:array<string,mixed>,tagIds:list<string>,updatedAt:int} $entitlement
	 */
	public function bookFromEntitlement(string $userId, array $entitlement): array
	{
		$book = $this->books->getBook($userId, (int)$entitlement['book']['id']);
		// Bytes authority is re-checked on every read, not inherited from the index.
		$this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		return $book;
	}

	/** @return array{uuid:string,book:array<string,mixed>,tagIds:list<string>,updatedAt:int} */
	public function resolveEntitlement(string $userId, string $uuid): array
	{
		$parsed = KoboEntitlement::parse($uuid);
		if ($parsed === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, $parsed['bookId']);
		if ((int)$book['fileId'] !== $parsed['fileId'] || !empty($book['hidden'])) {
			throw new NotFoundException();
		}
		$all = $this->entitledBooks($userId);
		if (!isset($all[$uuid])) {
			throw new NotFoundException();
		}
		return $all[$uuid];
	}

	// -------------------------------------------------------------- library

	/**
	 * @param array<string,mixed> $device
	 * @return array<string,mixed>
	 */
	public function syncLibrary(string $userId, array $device, string $authToken, ?string $syncToken): array
	{
		$deviceId = (int)$device['id'];
		$cursor = $this->cursorFromToken($syncToken, $deviceId);
		$fullSync = $cursor === null;
		$cursor = $cursor ?? 0;
		$now = time();
		$entitled = $this->entitledBooks($userId);
		$tags = $this->tags($userId);
		$tagById = [];
		foreach ($tags as $tag) {
			$tagById[$tag['TagId']] = $tag;
		}

		$delivered = $this->stateRowsForDevice($userId, $deviceId);
		$books = [];
		foreach ($entitled as $uuid => $entitlement) {
			$row = $delivered[$uuid] ?? null;
			// Delivered is delivered: drop it from the removal set whether or
			// not it is re-sent in this delta.
			unset($delivered[$uuid]);
			$changed = $row === null || $fullSync || (int)$entitlement['updatedAt'] > $cursor;
			if (!$changed) {
				continue;
			}
			$entry = $this->bookPayload($userId, $deviceId, $entitlement, $authToken);
			$stateBookmark = $entry['_stateBookmark'] ?? null;
			$statePercent = $entry['_statePercent'] ?? null;
			$stateStatus = $entry['_stateStatus'] ?? 'ReadyToRead';
			unset($entry['_stateBookmark'], $entry['_statePercent'], $entry['_stateStatus']);
			$books[] = $entry;
			$this->upsertState($userId, $deviceId, $entitlement, is_array($stateBookmark) ? $stateBookmark : null, $statePercent, (string)$stateStatus, null, 0);
		}
		// Whatever was delivered before and is no longer entitled is removed.
		foreach ($delivered as $uuid => $row) {
			$books[] = [
				'UUID' => $uuid,
				'EntitlementId' => $uuid,
				'Deleted' => true,
			];
			$this->deleteState((int)$row['id']);
		}

		$token = $this->tokenForCursor($now, $deviceId);
		return [
			'library' => [
				'books' => $books,
				'tags' => array_values($tagById),
			],
			'sync_results' => [
				'sync_token' => $token,
				'full_sync' => $fullSync,
			],
		];
	}

	/**
	 * @param array{uuid:string,book:array<string,mixed>,tagIds:list<string>,updatedAt:int} $entitlement
	 * @return array<string,mixed>
	 */
	private function bookPayload(string $userId, int $deviceId, array $entitlement, string $authToken): array
	{
		$book = $entitlement['book'];
		$state = $this->stateRow($deviceId, (int)$book['id'], $userId);
		$progress = $this->progress->getProgress($userId, (int)$book['id']);
		$base = $this->koboBase($authToken);
		$authors = is_array($book['authors'] ?? null) ? implode(', ', array_filter($book['authors'], 'is_string')) : '';
		$format = strtoupper((string)$book['format']) === 'KEPUB' ? 'KEPUB' : 'EPUB';
		$payload = [
			'UUID' => $entitlement['uuid'],
			'EntitlementId' => $entitlement['uuid'],
			'Title' => (string)$book['title'],
			'Author' => $authors,
			'Format' => $format,
			'DownloadUrl' => $base . '/v1/library/' . $entitlement['uuid'] . '/download',
			'CoverImageId' => $entitlement['uuid'],
			'Status' => 'Ready',
			'IsDownloaded' => false,
			'AddedDate' => gmdate('Y-m-d\TH:i:s\Z', (int)$book['createdAt']),
			'LastModified' => gmdate('Y-m-d\TH:i:s\Z', max((int)$book['updatedAt'], (int)($state['last_kobo_at'] ?? 0))),
			'Series' => $book['series'] ?? null,
			'SeriesNumber' => $book['seriesIndex'] ?? null,
			'Publisher' => $book['publisher'] ?? null,
			'PublicationDate' => $book['publishedAt'] ?? null,
			'Language' => $book['language'] ?? null,
			'Description' => $book['description'] ?? null,
			'PageCount' => $book['pageCount'] ?? null,
			'ISBN' => $this->isbn($book),
			'Tags' => $entitlement['tagIds'],
			'Rating' => (int)($book['rating'] ?? 0),
			'ContentType' => '6',
		];
		if ($progress !== null) {
			$bookmark = $state !== null && (int)$state['last_kobo_at'] >= (int)$progress['updatedAt'] && $state['kobo_bookmark'] !== null
				? json_decode((string)$state['kobo_bookmark'], true)
				: KoboEntitlement::bookmarkFromLocator($progress['locator'] ?? [], $progress['percent']);
			$payload['_stateBookmark'] = is_array($bookmark) ? $bookmark : null;
			$payload['_statePercent'] = $progress['percent'];
			$payload['_stateStatus'] = KoboEntitlement::koboStatus((string)$progress['status']);
		}
		return $payload;
	}

	/** @return array<string,mixed> */
	public function metadata(string $userId, string $uuid, string $authToken): array
	{
		$entitlement = $this->resolveEntitlement($userId, $uuid);
		$payload = $this->bookPayload($userId, 0, $entitlement, $authToken);
		unset($payload['_stateBookmark'], $payload['_statePercent'], $payload['_stateStatus']);
		$payload['RelatedEntitlements'] = [];
		$payload['ContributorRoles'] = [];
		$payload['IsSocialEnabled'] = false;
		$payload['IsPreview'] = false;
		return $payload;
	}

	/** @return array{bytes:string,mime:string}|null */
	public function cover(string $userId, string $uuid): ?array
	{
		$entitlement = $this->resolveEntitlement($userId, $uuid);
		$book = $entitlement['book'];
		// The user's explicit override wins over extracted metadata, exactly
		// like the web cover route.
		$override = $this->coverOverrides->get($userId, (int)$book['id']);
		if ($override !== null) {
			return $override;
		}
		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		return $this->metadata->coverFor($userId, $file, (string)$book['format']);
	}

	/**
	 * Decide how a book is delivered to the device.
	 *
	 * @param array<string,mixed> $prefs
	 * @return array{convert:bool,warning:?string}
	 */
	public function deliveryPlan(array $prefs, string $format, int $sizeBytes): array
	{
		$format = strtolower($format);
		if ($format === 'kepub') {
			return ['convert' => false, 'warning' => null];
		}
		if ($format !== 'epub') {
			return ['convert' => false, 'warning' => 'unsupported_format'];
		}
		$limit = (int)$prefs['kepubLimitMb'] * 1024 * 1024;
		if ($sizeBytes > $limit) {
			return ['convert' => false, 'warning' => 'over_conversion_limit'];
		}
		$wanted = (bool)$prefs['convertKepub'] || (bool)$prefs['twoWayProgress'] || (bool)$prefs['syncHighlights'];
		return ['convert' => $wanted, 'warning' => null];
	}

	/**
	 * @param array<string,mixed> $device
	 * @return array{response:'stream'|'temp',file?:mixed,tempPath?:string,filename:string,warning:?string}
	 */
	public function deliver(string $userId, array $device, string $uuid): array
	{
		$entitlement = $this->resolveEntitlement($userId, $uuid);
		$book = $entitlement['book'];
		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		$prefs = $this->prefs($userId);
		$plan = $this->deliveryPlan($prefs, (string)$book['format'], (int)$file->getSize());
		$filename = $this->safeFilename((string)$book['title']) . ($plan['convert'] ? '.kepub.epub' : '.epub');
		if (!$plan['convert']) {
			$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'download', 'success', $plan['warning']);
			return ['response' => 'stream', 'file' => $file, 'filename' => $filename, 'warning' => $plan['warning']];
		}
		$cached = $this->cachedKepub($file, (bool)$prefs['forceHyphenation']);
		if ($cached !== null) {
			$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'download', 'success', 'kepub_cached');
			return ['response' => 'temp', 'tempPath' => $cached, 'filename' => $filename, 'warning' => null];
		}
		$temp = tempnam(sys_get_temp_dir(), 'bkc-kobo-');
		if ($temp === false) {
			$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'download', 'failure', 'temp_unavailable');
			return ['response' => 'stream', 'file' => $file, 'filename' => $this->safeFilename((string)$book['title']) . '.epub', 'warning' => 'conversion_failed'];
		}
		@chmod($temp, 0600);
		$result = $this->files->withLocalCopy($file, function (string $source) use ($temp, $prefs): array {
			return $this->kepub->convert($source, $temp, (bool)$prefs['forceHyphenation']);
		}, (int)$prefs['kepubLimitMb'] * 1024 * 1024);
		if (!$result['ok']) {
			@unlink($temp);
			$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'download', 'failure', 'conversion_' . ($result['reason'] ?? 'failed'));
			return ['response' => 'stream', 'file' => $file, 'filename' => $this->safeFilename((string)$book['title']) . '.epub', 'warning' => 'conversion_failed'];
		}
		$this->storeKepub($file, $temp, (bool)$prefs['forceHyphenation']);
		$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'download', 'success', 'kepub_converted');
		return ['response' => 'temp', 'tempPath' => $temp, 'filename' => $filename, 'warning' => null];
	}

	// -------------------------------------------------------- reading state

	/** @return array<string,mixed> */
	public function readingState(string $userId, string $uuid): array
	{
		$entitlement = $this->resolveEntitlement($userId, $uuid);
		$book = $entitlement['book'];
		$progress = $this->progress->getProgress($userId, (int)$book['id']);
		$state = $this->stateRow(0, (int)$book['id'], $userId);
		$koboModified = $state !== null ? (int)$state['last_kobo_at'] : 0;
		$canonicalAt = $progress !== null ? (int)$progress['updatedAt'] : 0;
		$bookmark = null;
		$percent = null;
		$status = 'ReadyToRead';
		if ($progress !== null && $canonicalAt >= $koboModified) {
			$bookmark = KoboEntitlement::bookmarkFromLocator($progress['locator'] ?? [], $progress['percent']);
			$percent = $progress['percent'];
			$status = KoboEntitlement::koboStatus((string)$progress['status']);
		} elseif ($state !== null) {
			$bookmark = $state['kobo_bookmark'] !== null ? json_decode((string)$state['kobo_bookmark'], true) : null;
			$percent = $state['kobo_percent'] !== null ? (float)$state['kobo_percent'] : null;
			$status = (string)$state['kobo_status'];
		}
		$modified = max($koboModified, $canonicalAt);
		$entry = [
			'EntitlementId' => $uuid,
			'LastModified' => gmdate('Y-m-d\TH:i:s\Z', $modified > 0 ? $modified : time()),
			'PriorityTimestamp' => $modified,
			'StatusInfo' => [
				'Status' => $status,
				'TimesStartedReading' => $progress !== null && $progress['startedAt'] !== null ? 1 : 0,
				'LastTimeStartedReading' => $progress !== null && $progress['startedAt'] !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$progress['startedAt']) : null,
				'LastTimeFinishedReading' => $progress !== null && $progress['finishedAt'] !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$progress['finishedAt']) : null,
			],
			'Statistics' => ['SpentReadingMinutes' => 0, 'RemainingTimeMinutes' => 0],
		];
		if (is_array($bookmark)) {
			$entry['Bookmark'] = $bookmark;
		}
		if ($percent !== null) {
			$entry['Bookmark']['ProgressPercent'] = max(0.0, min(100.0, (float)$percent));
		}
		return ['ReadingStates' => [$entry]];
	}

	/**
	 * @param array<string,mixed> $device
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function pushReadingState(string $userId, array $device, array $payload): array
	{
		$states = $payload['ReadingStates'] ?? $payload;
		if (!is_array($states)) {
			throw new ValidationException('Invalid reading state.', ['state' => 'invalid']);
		}
		if (isset($states['EntitlementId']) || isset($states['Bookmark'])) {
			$states = [$states];
		}
		$prefs = $this->prefs($userId);
		$applied = 0;
		$skipped = 0;
		foreach ($states as $state) {
			if (!is_array($state)) {
				continue;
			}
			$uuid = is_scalar($state['EntitlementId'] ?? null) ? (string)$state['EntitlementId'] : (string)($state['UUID'] ?? '');
			try {
				$entitlement = $this->resolveEntitlement($userId, $uuid);
			} catch (NotFoundException) {
				$this->logActivity($userId, (int)$device['id'], null, 'reading_state', 'failure', 'unresolved_entitlement');
				$skipped++;
				continue;
			}
			$book = $entitlement['book'];
			$bookmark = is_array($state['Bookmark'] ?? null) ? $state['Bookmark'] : [];
			$modified = $this->parseTimestamp($state['LastModified'] ?? $state['PriorityTimestamp'] ?? null);
			$status = is_array($state['StatusInfo'] ?? null) && is_scalar($state['StatusInfo']['Status'] ?? null)
				? (string)$state['StatusInfo']['Status']
				: 'ReadyToRead';
			$percent = is_numeric($bookmark['ProgressPercent'] ?? null) ? (float)$bookmark['ProgressPercent'] : null;
			$canonicalStatus = $this->canonicalStatusFor($status, $percent, $prefs);
			$this->upsertState(
				$userId,
				(int)$device['id'],
				$entitlement,
				$bookmark,
				$percent,
				$status,
				is_scalar($state['LastModified'] ?? null) ? (string)$state['LastModified'] : null,
				$modified,
			);
			if (!(bool)$prefs['twoWayProgress']) {
				$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'reading_state', 'success', 'stored_only');
				continue;
			}
			$locator = KoboEntitlement::locatorFromBookmark($bookmark, (int)$book['fileId'], 'kobo-' . (int)$device['id'], $modified);
			try {
				$this->applyCanonical($userId, (int)$book['id'], $locator, $percent, $canonicalStatus, $modified, (int)$device['id']);
				$applied++;
				$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'reading_state', 'success', 'canonical_updated');
			} catch (\Throwable $e) {
				$skipped++;
				$this->logActivity($userId, (int)$device['id'], (int)$book['id'], 'reading_state', 'failure', get_class($e));
			}
		}
		return ['applied' => $applied, 'skipped' => $skipped];
	}

	/**
	 * @param array<string,mixed> $locator
	 */
	private function applyCanonical(string $userId, int $bookId, array $locator, ?float $percent, string $status, int $deviceTs, int $deviceId): void
	{
		$current = $this->progress->getProgress($userId, $bookId);
		if ($current !== null && $deviceTs > 0 && $deviceTs < (int)$current['updatedAt']) {
			// Older device state never overwrites a newer canonical position.
			return;
		}
		$base = $current !== null ? (int)$current['version'] : null;
		// A device "ReadyToRead" must not regress a book already being read;
		// only explicit Reading/Finished device statuses are manual choices.
		$saveStatus = $status;
		$manual = true;
		if ($status === 'unread' && $current !== null) {
			$saveStatus = (string)$current['status'];
			$manual = false;
		}
		$idempotency = 'kobo:' . $deviceId . ':' . ($locator['fragment'] ?? '') . ':' . (string)$percent . ':' . $deviceTs;
		try {
			$this->progress->saveProgress($userId, $bookId, $locator, $percent, $saveStatus, 'kobo', $base, $manual, $idempotency);
		} catch (ConflictException) {
			$fresh = $this->progress->getProgress($userId, $bookId);
			if ($fresh === null || $deviceTs >= (int)$fresh['updatedAt']) {
				$this->progress->saveProgress($userId, $bookId, $locator, $percent, $saveStatus, 'kobo', $fresh !== null ? (int)$fresh['version'] : null, $manual, $idempotency);
			}
		}
	}

	/** @param array<string,mixed> $prefs */
	private function canonicalStatusFor(string $koboStatus, ?float $percent, array $prefs): string
	{
		$mapped = KoboEntitlement::canonicalStatus($koboStatus);
		if ($mapped === 'read') {
			return 'read';
		}
		if ($percent !== null && $percent >= (float)$prefs['markFinishedThreshold']) {
			return 'read';
		}
		if ($mapped === 'reading' || ($percent !== null && $percent >= (float)$prefs['markReadingThreshold'])) {
			return 'reading';
		}
		return $mapped;
	}

	// ------------------------------------------------------------- analytics

	/**
	 * Kobo analytics → reading sessions and ratings.
	 *
	 * Events are untrusted: unknown shapes are ignored, book references are
	 * resolved through the owner's own index, and a session is only created
	 * when the active time is at least MIN_SESSION_SECONDS.
	 *
	 * @param array<string,mixed> $device
	 * @param array<mixed> $events
	 * @return array{events:int,sessions:int,ratings:int,skipped:int}
	 */
	public function analytics(string $userId, array $device, array $events): array
	{
		$normalized = [];
		foreach ($events as $event) {
			if (!is_array($event)) {
				continue;
			}
			$event = $this->normalizeEvent($event);
			if ($event !== null) {
				$normalized[] = $event;
			}
		}
		usort($normalized, static fn(array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

		$sessions = 0;
		$ratings = 0;
		$skipped = 0;
		$open = [];
		$secondsByBook = [];
		foreach ($normalized as $event) {
			$uuid = $event['entitlementId'];
			if ($uuid === null) {
				$skipped++;
				continue;
			}
			try {
				$entitlement = $this->resolveEntitlement($userId, $uuid);
				$bookId = (int)$entitlement['book']['id'];
			} catch (NotFoundException) {
				$this->logActivity($userId, (int)$device['id'], null, 'analytics', 'failure', 'unresolved_entitlement');
				$skipped++;
				continue;
			}
			if ($event['rating'] !== null) {
				$this->setRating($userId, $bookId, $event['rating']);
				$ratings++;
			}
			if ($event['type'] === 'open') {
				$open[$bookId] = $event['timestamp'];
				continue;
			}
			if ($event['type'] === 'close' || $event['type'] === 'read') {
				$startedAt = $open[$bookId] ?? $event['timestamp'];
				$gap = max(0, $event['timestamp'] - $startedAt);
				$active = $event['seconds'] !== null ? min($gap > 0 ? $gap : $event['seconds'], $event['seconds']) : min($gap, self::SESSION_GAP_SECONDS);
				if ($event['type'] === 'close') {
					unset($open[$bookId]);
				}
				$secondsByBook[$bookId] = [
					'startedAt' => $startedAt,
					'endedAt' => $event['timestamp'],
					'seconds' => ($secondsByBook[$bookId]['seconds'] ?? 0) + $active,
				];
			}
		}
		foreach ($secondsByBook as $bookId => $session) {
			if ($session['seconds'] < self::MIN_SESSION_SECONDS) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::SESSIONS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'client' => $qb->createNamedParameter('kobo'),
				'started_at' => $qb->createNamedParameter($session['startedAt'], IQueryBuilder::PARAM_INT),
				'ended_at' => $qb->createNamedParameter($session['endedAt'], IQueryBuilder::PARAM_INT),
				'seconds' => $qb->createNamedParameter((int)round($session['seconds']), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$sessions++;
		}
		$this->logActivity($userId, (int)$device['id'], null, 'analytics', 'success', null);
		return ['events' => count($normalized), 'sessions' => $sessions, 'ratings' => $ratings, 'skipped' => $skipped];
	}

	/** @return array{type:string,entitlementId:?string,timestamp:int,seconds:?int,rating:?int}|null */
	private function normalizeEvent(array $event): ?array
	{
		$rawType = $event['EventType'] ?? $event['Type'] ?? $event['type'] ?? $event['Event'] ?? $event['event'] ?? '';
		$type = strtolower(preg_replace('/[^a-z]/i', '', is_scalar($rawType) ? (string)$rawType : '') ?? '');
		$mapped = match (true) {
			in_array($type, ['openbook', 'bookopened', 'open'], true) => 'open',
			in_array($type, ['closebook', 'bookclosed', 'leavebook', 'close'], true) => 'close',
			in_array($type, ['readbook', 'bookread', 'pageread', 'read'], true) => 'read',
			in_array($type, ['ratebook', 'ratingchanged', 'rating'], true) => 'rate',
			default => null,
		};
		if ($mapped === null) {
			return null;
		}
		$uuidRaw = $event['BookEntitlementId'] ?? $event['EntitlementId'] ?? $event['BookId'] ?? $event['book_id'] ?? null;
		$timestamp = $this->parseTimestamp($event['Timestamp'] ?? $event['timestamp'] ?? $event['EventTime'] ?? null);
		if ($timestamp <= 0) {
			$timestamp = time();
		}
		$secondsRaw = $event['SecondsRead'] ?? $event['TimeSpentReading'] ?? $event['Duration'] ?? $event['duration'] ?? null;
		$ratingRaw = $event['Rating'] ?? $event['rating'] ?? null;
		return [
			'type' => $mapped === 'rate' ? 'rate' : $mapped,
			'entitlementId' => is_scalar($uuidRaw) && (string)$uuidRaw !== '' ? (string)$uuidRaw : null,
			'timestamp' => $timestamp,
			'seconds' => is_numeric($secondsRaw) ? max(0, (int)$secondsRaw) : null,
			'rating' => $mapped === 'rate' && is_numeric($ratingRaw) ? max(0, min(5, (int)$ratingRaw)) : null,
		];
	}

	private function parseTimestamp(mixed $value): int
	{
		if (is_int($value) || is_float($value)) {
			return (int)$value;
		}
		if (is_string($value) && $value !== '') {
			if (ctype_digit($value)) {
				return (int)$value;
			}
			$parsed = strtotime($value);
			return $parsed !== false ? $parsed : 0;
		}
		return 0;
	}

	// ------------------------------------------------------ tags & ratings

	/** @return list<array{TagId:string,Name:string,Type:string,IsSynced:bool}> */
	public function tags(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')->from(Schema::COLLECTIONS)
			->where($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('sync_kobo', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => [
			'TagId' => $this->tagId((int)$row['id']),
			'Name' => (string)$row['name'],
			'Type' => 'UserTag',
			'IsSynced' => true,
		], $rows);
	}

	/** @return array{TagId:string,Name:string,Type:string,IsSynced:bool} */
	public function createTag(string $userId, string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			throw new ValidationException('A tag name is required.', ['name' => 'required']);
		}
		$collection = $this->collections->create($userId, mb_substr($name, 0, 255));
		$this->collections->update($userId, (int)$collection['id'], ['syncKobo' => true]);
		$this->audit->log($userId, 'kobo.tag_created', 'collection', (string)$collection['id'], []);
		return [
			'TagId' => $this->tagId((int)$collection['id']),
			'Name' => (string)$collection['name'],
			'Type' => 'UserTag',
			'IsSynced' => true,
		];
	}

	public function deleteTag(string $userId, string $tagId): void
	{
		$id = $this->collectionIdFromTag($tagId);
		if ($id === null) {
			throw new NotFoundException();
		}
		$this->collections->update($userId, $id, ['syncKobo' => false]);
		$this->audit->log($userId, 'kobo.tag_disabled', 'collection', (string)$id, []);
	}

	/** @return array{rating:int|null} */
	public function rate(string $userId, string $uuid, int $rating): array
	{
		$entitlement = $this->resolveEntitlement($userId, $uuid);
		$bookId = (int)$entitlement['book']['id'];
		$this->setRating($userId, $bookId, max(0, min(5, $rating)));
		$this->audit->log($userId, 'kobo.rating_changed', 'book', (string)$bookId, ['rating' => $rating]);
		return ['rating' => $rating > 0 ? $rating : null];
	}

	private function setRating(string $userId, int $bookId, int $rating): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('rating', $qb->createNamedParameter($rating > 0 ? $rating : null, $rating > 0 ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	// --------------------------------------------------------- activity log

	public function logActivity(string $userId, ?int $deviceId, ?int $bookId, string $eventType, string $result, ?string $errorClass): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::KOBO_ACTIVITY)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'device_id' => $qb->createNamedParameter($deviceId, $deviceId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'book_id' => $qb->createNamedParameter($bookId, $bookId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'event_type' => $qb->createNamedParameter($eventType),
			'result' => $qb->createNamedParameter($result),
			'error_class' => $qb->createNamedParameter($errorClass),
			'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/** @return list<array<string,mixed>> */
	public function activity(string $userId, bool $failuresOnly = false, int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.*', 'd.name AS device_name')->from(Schema::KOBO_ACTIVITY, 'a')
			->leftJoin('a', Schema::KOBO_DEVICES, 'd', $qb->expr()->eq('d.id', 'a.device_id'))
			->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($userId)))
			->orderBy('a.created_at', 'DESC')->addOrderBy('a.id', 'DESC')
			->setMaxResults(max(1, min(500, $limit)));
		if ($failuresOnly) {
			$qb->andWhere($qb->expr()->eq('a.result', $qb->createNamedParameter('failure')));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn(array $row): array => [
			'id' => (int)$row['id'],
			'deviceId' => $row['device_id'] !== null ? (int)$row['device_id'] : null,
			'deviceName' => $row['device_name'] ?? null,
			'bookId' => $row['book_id'] !== null ? (int)$row['book_id'] : null,
			'eventType' => (string)$row['event_type'],
			'result' => (string)$row['result'],
			'errorClass' => $row['error_class'] ?? null,
			'createdAt' => (int)$row['created_at'],
		], $rows);
	}

	// --------------------------------------------------------------- state

	/** @return array<string,array<string,mixed>> keyed by entitlement id */
	private function stateRowsForDevice(string $userId, int $deviceId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOBO_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('device_id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[(string)$row['entitlement_id']] = $row;
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	private function stateRow(int $deviceId, int $bookId, ?string $userId = null): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOBO_STATE)
			->where($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		if ($deviceId > 0) {
			$qb->andWhere($qb->expr()->eq('device_id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)));
		}
		if ($userId !== null) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		$qb->orderBy('last_kobo_at', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/**
	 * @param array{uuid:string,book:array<string,mixed>,tagIds:list<string>,updatedAt:int} $entitlement
	 * @param array<string,mixed>|null $bookmark
	 */
	private function upsertState(string $userId, int $deviceId, array $entitlement, ?array $bookmark, mixed $percent, string $status, ?string $modified, int $koboAt): void
	{
		$bookId = (int)$entitlement['book']['id'];
		$now = time();
		$existing = $this->stateRow($deviceId, $bookId, $userId);
		$bookmarkJson = $bookmark !== null ? json_encode($bookmark, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
		if ($existing !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::KOBO_STATE)
				->set('entitlement_id', $qb->createNamedParameter($entitlement['uuid']))
				->set('file_id', $qb->createNamedParameter((int)$entitlement['book']['fileId'], IQueryBuilder::PARAM_INT));
			if ($bookmark !== null) {
				$qb->set('kobo_bookmark', $qb->createNamedParameter($bookmarkJson))
					->set('kobo_percent', $qb->createNamedParameter($percent))
					->set('kobo_status', $qb->createNamedParameter($status))
					->set('last_kobo_at', $qb->createNamedParameter($koboAt > 0 ? $koboAt : $now, IQueryBuilder::PARAM_INT));
			}
			if ($modified !== null) {
				$qb->set('kobo_modified', $qb->createNamedParameter($modified));
			}
			$qb->set('last_canonical_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::KOBO_STATE)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'device_id' => $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$entitlement['book']['fileId'], IQueryBuilder::PARAM_INT),
			'entitlement_id' => $qb->createNamedParameter($entitlement['uuid']),
			'kobo_bookmark' => $qb->createNamedParameter($bookmarkJson),
			'kobo_percent' => $qb->createNamedParameter($percent),
			'kobo_status' => $qb->createNamedParameter($status),
			'kobo_modified' => $qb->createNamedParameter($modified),
			'last_kobo_at' => $qb->createNamedParameter($koboAt > 0 ? $koboAt : 0, IQueryBuilder::PARAM_INT),
			'last_canonical_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	private function deleteState(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::KOBO_STATE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * The device asks to forget a delivered book. Only the device state row is
	 * removed; the library entry and canonical progress stay untouched.
	 */
	public function forgetDelivered(string $userId, int $deviceId, string $uuid): void
	{
		$parsed = KoboEntitlement::parse($uuid);
		if ($parsed === null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::KOBO_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('device_id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($parsed['bookId'], IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->logActivity($userId, $deviceId, $parsed['bookId'], 'book_deleted', 'success', null);
	}

	public function deleteAllStateForUser(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::KOBO_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::KOBO_ACTIVITY)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	// ---------------------------------------------------------------- cache

	private function cachedKepub(\OCP\Files\File $file, bool $hyphenation): ?string
	{
		$key = KoboEntitlement::kepubCacheKey((int)$file->getId(), (string)$file->getEtag(), $hyphenation);
		try {
			$folder = $this->appData->getFolder(self::CACHE_FOLDER);
		} catch (FilesNotFoundException) {
			return null;
		}
		try {
			$cached = $folder->getFile($key . '.kepub');
		} catch (FilesNotFoundException) {
			return null;
		}
		$temp = tempnam(sys_get_temp_dir(), 'bkc-kobo-');
		if ($temp === false) {
			return null;
		}
		@chmod($temp, 0600);
		$in = $cached->fopen('rb');
		$out = fopen($temp, 'wb');
		if ($in === false || $out === false) {
			if (is_resource($in)) {
				fclose($in);
			}
			if (is_resource($out)) {
				fclose($out);
			}
			@unlink($temp);
			return null;
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		return $temp;
	}

	private function storeKepub(\OCP\Files\File $file, string $path, bool $hyphenation): void
	{
		try {
			$folder = $this->appData->getFolder(self::CACHE_FOLDER);
		} catch (FilesNotFoundException) {
			$folder = $this->appData->newFolder(self::CACHE_FOLDER);
		}
		$this->pruneCache($folder);
		$key = KoboEntitlement::kepubCacheKey((int)$file->getId(), (string)$file->getEtag(), $hyphenation);
		try {
			$target = $folder->getFile($key . '.kepub');
		} catch (FilesNotFoundException) {
			$target = $folder->newFile($key . '.kepub');
		}
		$in = fopen($path, 'rb');
		if ($in === false) {
			return;
		}
		$target->putContent(stream_get_contents($in) ?: '');
		fclose($in);
	}

	private function pruneCache(ISimpleFolder $folder): void
	{
		$entries = $folder->getDirectoryListing();
		if (count($entries) < self::MAX_CACHE_FILES) {
			return;
		}
		usort($entries, static fn($a, $b): int => $a->getMTime() <=> $b->getMTime());
		$remove = count($entries) - self::MAX_CACHE_FILES + 1;
		for ($i = 0; $i < $remove; $i++) {
			try {
				$entries[$i]->delete();
			} catch (\Throwable $e) {
				// best-effort: the Kobo cache is bounded again on the next sync.
				$this->logger->debug('BookCheck Kobo cache entry kept', ['errorClass' => $e::class]);
			}
		}
	}

	// ---------------------------------------------------------------- misc

	public function koboBase(string $authToken): string
	{
		return rtrim($this->urlGenerator->getAbsoluteURL('/index.php/apps/bookcheck/kobo/' . rawurlencode($authToken)), '/');
	}

	private function tagId(int $collectionId): string
	{
		return 'bkc-tag-' . $collectionId;
	}

	private function collectionIdFromTag(string $tagId): ?int
	{
		return preg_match('/^bkc-tag-(\d+)$/', $tagId, $m) === 1 ? (int)$m[1] : null;
	}

	/** @param array<string,mixed> $book */
	private function isbn(array $book): ?string
	{
		$identifiers = $book['identifiers'] ?? [];
		if (!is_array($identifiers)) {
			return null;
		}
		foreach (['isbn13', 'isbn', 'isbn10'] as $type) {
			if (isset($identifiers[$type]) && is_scalar($identifiers[$type])) {
				$value = (string)$identifiers[$type];
				if ($value !== '') {
					return $value;
				}
			}
		}
		foreach ($identifiers as $value) {
			if (is_scalar($value) && preg_match('/^97[89]\d{10}$/', (string)$value) === 1) {
				return (string)$value;
			}
		}
		return null;
	}

	private function safeFilename(string $name): string
	{
		$name = str_replace(["\r", "\n", "\0", '"', '\\', '/', ':', '*', '?', '<', '>', '|'], '', $name);
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		if ($name === '' || $name === '.' || $name === '..') {
			$name = 'book';
		}
		return mb_substr($name, 0, 180);
	}

	private function tokenForCursor(int $cursor, int $deviceId): string
	{
		$payload = $cursor . '.' . $deviceId;
		$check = substr(hash('sha256', $payload . ':' . self::SYNC_TOKEN_SALT), 0, 12);
		return rtrim(strtr(base64_encode($payload . '.' . $check), '+/', '-_'), '=');
	}

	private function cursorFromToken(?string $token, int $deviceId): ?int
	{
		if ($token === null || $token === '') {
			return null;
		}
		$padded = strtr($token, '-_', '+/');
		$padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
		$decoded = base64_decode($padded, true);
		if ($decoded === false || preg_match('/^(\d+)\.(\d+)\.([0-9a-f]{12})$/', $decoded, $m) !== 1) {
			return null;
		}
		if ((int)$m[2] !== $deviceId) {
			return null;
		}
		if (!hash_equals(substr(hash('sha256', $m[1] . '.' . $m[2] . ':' . self::SYNC_TOKEN_SALT), 0, 12), $m[3])) {
			return null;
		}
		return (int)$m[1];
	}
}
