<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\IDBConnection;

/**
 * FM-13: KOReader sync domain.
 *
 * Credentials are per-device secrets (`bkc_kr_…`), stored only as sha256 and
 * sent as HTTP Basic `nextcloud-uid:credential`. Every book reference resolves
 * through the uid's own index; a content hash never matches a foreign book.
 */
class KoreaderService
{
	public const CREDENTIAL_PREFIX = 'bkc_kr_';
	public const PREF_KEY = 'koreader';
	public const SESSION_GAP_SECONDS = 1800;
	public const MIN_SESSION_SECONDS = 10;

	/** @var array<string,mixed> */
	public const DEFAULT_PREFS = [
		'syncEnabled' => true,
		'twoWayProgress' => true,
		'syncHighlights' => true,
	];

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private FileAccessService $files,
		private AnnotationService $annotations,
		private ProgressService $progress,
		private PreferenceService $preferences,
		private IntegrationPermissionService $permissions,
		private AuditService $audit,
	) {
	}

	// -------------------------------------------------------------- devices

	/** @return array{device:array<string,mixed>,credential:string} */
	public function createDevice(string $userId, string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			$name = 'KOReader';
		}
		$credential = self::CREDENTIAL_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::KOREADER_DEVICES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter(mb_substr($name, 0, 255)),
			'credential_hash' => $qb->createNamedParameter(hash('sha256', $credential)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'koreader.device_created', 'koreader_device', (string)$id, ['name' => $name]);
		return ['device' => $this->serializeDevice($this->deviceRow($userId, $id)), 'credential' => $credential];
	}

	/** @return list<array<string,mixed>> */
	public function listDevices(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOREADER_DEVICES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->serializeDevice($row), $rows);
	}

	public function renameDevice(string $userId, int $deviceId, string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			throw new ValidationException('A device name is required.', ['name' => 'required']);
		}
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::KOREADER_DEVICES)
			->set('name', $qb->createNamedParameter(mb_substr($name, 0, 255)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		if ($updated === 0) {
			throw new NotFoundException();
		}
		return $this->serializeDevice($this->deviceRow($userId, $deviceId));
	}

	public function revokeDevice(string $userId, int $deviceId): void
	{
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::KOREADER_DEVICES)
			->set('revoked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('revoked_at'))
			->executeStatement();
		if ($updated === 0) {
			throw new NotFoundException();
		}
		$this->audit->log($userId, 'koreader.device_revoked', 'koreader_device', (string)$deviceId, []);
	}

	/**
	 * Basic-auth credential check: username must be the owning Nextcloud uid.
	 *
	 * @return array<string,mixed>|null
	 */
	public function authenticate(string $username, string $credential): ?array
	{
		if ($username === '' || !str_starts_with($credential, self::CREDENTIAL_PREFIX)) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOREADER_DEVICES)
			->where($qb->expr()->eq('credential_hash', $qb->createNamedParameter(hash('sha256', $credential))))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($username)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		if (!$this->permissions->isAllowed($username, IntegrationPermissionService::KOREADER)) {
			return null;
		}
		if (!(bool)$this->prefs($username)['syncEnabled']) {
			return null;
		}
		return $row;
	}

	public function touchDevice(int $deviceId, ?string $pluginVersion = null, bool $synced = false): void
	{
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::KOREADER_DEVICES)
			->set('last_seen_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
		if ($synced) {
			$qb->set('last_sync_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
		}
		if ($pluginVersion !== null && preg_match('/^[0-9A-Za-z._-]{1,32}$/', $pluginVersion) === 1) {
			$qb->set('plugin_version', $qb->createNamedParameter($pluginVersion));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	// ---------------------------------------------------------------- prefs

	/** @return array<string,mixed> */
	public function prefs(string $userId): array
	{
		$stored = $this->preferences->getJson($userId, self::PREF_KEY) ?? [];
		$prefs = self::DEFAULT_PREFS;
		foreach (self::DEFAULT_PREFS as $key => $default) {
			if (array_key_exists($key, $stored)) {
				$prefs[$key] = (bool)$stored[$key];
			}
		}
		return $prefs;
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function savePrefs(string $userId, array $input): array
	{
		$prefs = $this->prefs($userId);
		foreach (self::DEFAULT_PREFS as $key => $default) {
			if (array_key_exists($key, $input)) {
				$value = $input[$key];
				$prefs[$key] = is_bool($value) ? $value : in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
			}
		}
		$this->preferences->saveJson($userId, self::PREF_KEY, $prefs);
		$this->audit->log($userId, 'koreader.preferences_changed', 'user', $userId, ['keys' => array_keys($input)]);
		return $prefs;
	}

	// -------------------------------------------------------------- catalog

	/** @return list<array<string,mixed>> */
	public function catalog(string $userId, int $limit = 200): array
	{
		$books = $this->books->listBooks($userId, null, '', max(1, min(200, $limit)));
		$out = [];
		foreach ($books as $book) {
			$out[] = [
				'bookId' => (int)$book['id'],
				'fileId' => (int)$book['fileId'],
				'title' => (string)$book['title'],
				'authors' => $book['authors'],
				'format' => (string)$book['format'],
				'status' => (string)$book['status'],
				'downloadUrl' => null, // filled by the controller (absolute route URL)
			];
		}
		return $out;
	}

	/**
	 * Record the content hash of a file the plugin just downloaded, so the
	 * device's later progress uploads match this exact book and no other.
	 */
	public function recordDownload(string $userId, array $device, int $bookId, File $file, string $documentHash): array
	{
		$book = $this->books->getBook($userId, $bookId);
		if ((int)$book['fileId'] !== (int)$file->getId()) {
			throw new NotFoundException();
		}
		$documentHash = strtolower(trim($documentHash));
		if (preg_match('/^[0-9a-f]{32,64}$/', $documentHash) !== 1) {
			throw new ValidationException('Invalid document hash.', ['document' => 'invalid']);
		}
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row !== null && (int)$row['book_id'] !== $bookId) {
			// A hash already bound to another book is never re-bound.
			throw new NotFoundException();
		}
		$this->upsertState($userId, (int)$device['id'], $book, $documentHash, (string)$file->getEtag());
		return ['matched' => true, 'bookId' => $bookId, 'document' => $documentHash];
	}

	// ------------------------------------------------------------- progress

	/**
	 * @param array<string,mixed> $device
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function pushProgress(string $userId, array $device, array $payload): array
	{
		$document = is_scalar($payload['document'] ?? null) ? (string)$payload['document'] : '';
		$resolved = $this->resolveDocument($userId, $document, $payload);
		$book = $resolved['book'];
		$row = $resolved['state'];
		$progress = is_scalar($payload['progress'] ?? null) ? (string)$payload['progress'] : '';
		$percentageRaw = $payload['percentage'] ?? null;
		if ($progress === '' || !is_numeric($percentageRaw)) {
			throw new ValidationException('Progress payload is incomplete.', ['progress' => 'invalid']);
		}
		$percentage = max(0.0, min(1.0, (float)$percentageRaw));
		$deviceName = is_scalar($payload['device'] ?? null) ? mb_substr((string)$payload['device'], 0, 64) : 'KOReader';
		$timestamp = is_numeric($payload['timestamp'] ?? null) ? (int)$payload['timestamp'] : time();
		// The index etag is a hint; the file node is the authority (AC-FA-4).
		$currentEtag = $this->currentEtag($userId, $book);
		$stale = $row['etag_at_sync'] !== null && $row['etag_at_sync'] !== '' && $currentEtag !== (string)$row['etag_at_sync'];
		$statusRaw = is_scalar($payload['status'] ?? null) ? (string)$payload['status'] : '';
		$status = $this->mapStatus($statusRaw, $percentage);
		$this->storeDeviceProgress($userId, (int)$device['id'], $book, $document, $progress, $percentage, $statusRaw, null, $timestamp, $stale);
		if ($stale) {
			return ['document' => $document, 'stale' => true, 'applied' => false];
		}
		$applied = $this->applyProgress($userId, $book, $progress, $percentage, $status, $timestamp);
		return [
			'document' => $document,
			'progress' => $progress,
			'percentage' => $percentage,
			'device' => $deviceName,
			'device_id' => (string)$device['id'],
			'timestamp' => $timestamp,
			'stale' => false,
			'applied' => $applied,
		];
	}

	/** @return array<string,mixed> */
	public function pullProgress(string $userId, string $documentHash): array
	{
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$current = $this->progress->getProgress($userId, (int)$book['id']);
		if ($current === null && ($row['progress'] === null || $row['progress'] === '')) {
			// The document is matched but no position exists yet.
			throw new NotFoundException();
		}
		$byCanonical = $current !== null && (int)$current['updatedAt'] >= (int)$row['last_sync_at'];
		$locator = $byCanonical ? ($current['locator'] ?? []) : $this->decodeJson($row['progress']);
		$percentage = $byCanonical ? (max(0.0, min(100.0, (float)($current['percent'] ?? 0))) / 100) : (float)($row['percentage'] ?? 0);
		return [
			'document' => $documentHash,
			'progress' => is_array($locator) && isset($locator['fragment']) ? (string)$locator['fragment'] : '',
			'percentage' => $percentage,
			'device' => 'BookCheck',
			'device_id' => 'bookcheck',
			'timestamp' => $byCanonical && $current !== null ? (int)$current['updatedAt'] : (int)$row['last_sync_at'],
			'stale' => (int)$row['stale'] === 1,
			'bookId' => (int)$book['id'],
			'title' => (string)$book['title'],
		];
	}

	/**
	 * @param array<string,mixed> $book
	 */
	private function applyProgress(string $userId, array $book, string $progress, float $percentage, string $status, int $timestamp): bool
	{
		$current = $this->progress->getProgress($userId, (int)$book['id']);
		if ($current !== null && $timestamp < (int)$current['updatedAt']) {
			return false; // older device event never overwrites newer canonical state
		}
		$percent = $percentage * 100;
		$locator = ['kind' => 'koreader', 'fileId' => (int)$book['fileId'], 'fragment' => $progress, 'progression' => $percentage, 'clientTimestamp' => $timestamp];
		$base = $current !== null ? (int)$current['version'] : null;
		$manual = in_array($status, ['read', 'abandoned', 'on_hold'], true);
		$idempotency = 'koreader:' . $book['id'] . ':' . md5($progress) . ':' . (string)$percentage . ':' . $timestamp;
		try {
			$this->progress->saveProgress($userId, (int)$book['id'], $locator, $percent, $status, 'koreader', $base, $manual, $idempotency);
			return true;
		} catch (ConflictException) {
			$fresh = $this->progress->getProgress($userId, (int)$book['id']);
			if ($fresh === null || $timestamp >= (int)$fresh['updatedAt']) {
				$this->progress->saveProgress($userId, (int)$book['id'], $locator, $percent, $status, 'koreader', $fresh !== null ? (int)$fresh['version'] : null, $manual, $idempotency);
				return true;
			}
			return false;
		}
	}

	private function mapStatus(string $deviceStatus, float $percentage): string
	{
		return match (strtolower(trim($deviceStatus))) {
			'complete', 'completed', 'read', 'finished' => 'read',
			'abandoned' => 'abandoned',
			'on_hold', 'onhold', 'paused' => 'on_hold',
			'rereading' => 'rereading',
			'reading' => 'reading',
			default => $percentage >= 0.95 ? 'read' : ($percentage > 0 ? 'reading' : 'unread'),
		};
	}

	// ---------------------------------------------------------- page events

	/**
	 * Cluster page-stat events into sessions (30-min gap, ignore <10 s) and
	 * recompute after a late fill-in by replacing this document's derived
	 * sessions in the affected range.
	 *
	 * @param array<string,mixed> $device
	 * @param array<string,mixed> $payload
	 * @return array{sessions:int,events:int,ignored:int}
	 */
	public function postEvents(string $userId, array $device, array $payload): array
	{
		$document = is_scalar($payload['document'] ?? null) ? (string)$payload['document'] : '';
		$resolved = $this->resolveDocument($userId, $document, $payload);
		$book = $resolved['book'];
		$row = $resolved['state'];
		$incoming = is_array($payload['events'] ?? null) ? $payload['events'] : [$payload];
		$events = $this->decodeJson($row['events_json']);
		if (!is_array($events)) {
			$events = [];
		}
		$added = 0;
		foreach ($incoming as $event) {
			if (!is_array($event)) {
				continue;
			}
			$ts = $event['timestamp'] ?? $event['time'] ?? $event['start_time'] ?? null;
			if (!is_numeric($ts)) {
				continue;
			}
			$events[] = [
				't' => (int)$ts,
				'page' => is_numeric($event['page'] ?? null) ? (int)$event['page'] : null,
				'total' => is_numeric($event['total_pages'] ?? null) ? (int)$event['total_pages'] : (is_numeric($event['total'] ?? null) ? (int)$event['total'] : null),
			];
			$added++;
		}
		$events = array_slice($events, -2000);
		usort($events, static fn(array $a, array $b): int => $a['t'] <=> $b['t']);
		$events = array_values(array_filter($events, static fn(array $e): bool => $e['t'] > 0));
		$clusters = $this->clusterEvents($events);

		// Replace this document's KOReader sessions in the covered range.
		$min = $events !== [] ? $events[0]['t'] : 0;
		$max = $events !== [] ? $events[count($events) - 1]['t'] : 0;
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::SESSIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('client', $qb->createNamedParameter('koreader')))
			->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($min, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('started_at', $qb->createNamedParameter($max + self::SESSION_GAP_SECONDS, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$written = 0;
		foreach ($clusters as $cluster) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::SESSIONS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT),
				'client' => $qb->createNamedParameter('koreader'),
				'started_at' => $qb->createNamedParameter($cluster['start'], IQueryBuilder::PARAM_INT),
				'ended_at' => $qb->createNamedParameter($cluster['end'], IQueryBuilder::PARAM_INT),
				'seconds' => $qb->createNamedParameter($cluster['seconds'], IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$written++;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::KOREADER_STATE)
			->set('events_json', $qb->createNamedParameter(json_encode($events)))
			->set('last_sync_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return ['sessions' => $written, 'events' => $added, 'ignored' => max(0, count($events) - $this->countClustered($clusters))];
	}

	/**
	 * @param list<array{t:int,page:?int,total:?int}> $events
	 * @return list<array{start:int,end:int,seconds:int}>
	 */
	public function clusterEvents(array $events): array
	{
		$clusters = [];
		$start = null;
		$last = null;
		foreach ($events as $event) {
			$t = $event['t'];
			if ($start === null) {
				$start = $t;
			} elseif ($t - $last > self::SESSION_GAP_SECONDS) {
				$seconds = $last - $start;
				if ($seconds >= self::MIN_SESSION_SECONDS) {
					$clusters[] = ['start' => $start, 'end' => $last, 'seconds' => $seconds];
				}
				$start = $t;
			}
			$last = $t;
		}
		if ($start !== null && $last !== null) {
			$seconds = $last - $start;
			if ($seconds >= self::MIN_SESSION_SECONDS) {
				$clusters[] = ['start' => $start, 'end' => $last, 'seconds' => $seconds];
			}
		}
		return $clusters;
	}

	private function countClustered(array $clusters): int
	{
		return array_sum(array_map(static fn(array $c): int => 2, $clusters));
	}

	// ------------------------------------------------------- status/rating

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function postState(string $userId, array $device, array $payload): array
	{
		$document = is_scalar($payload['document'] ?? null) ? (string)$payload['document'] : '';
		$resolved = $this->resolveDocument($userId, $document, $payload);
		$book = $resolved['book'];
		$row = $resolved['state'];
		$status = is_scalar($payload['status'] ?? null) ? (string)$payload['status'] : null;
		$ratingRaw = $payload['rating'] ?? null;
		$timestamp = is_numeric($payload['timestamp'] ?? null) ? (int)$payload['timestamp'] : time();
		$canonicalStatus = $status !== null ? $this->mapStatus($status, (float)($row['percentage'] ?? 0)) : null;
		// Missing rating never clears; only an explicit 0 does.
		$rating = is_numeric($ratingRaw) ? max(0, min(5, (int)$ratingRaw)) : null;

		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::KOREADER_STATE)
			->set('device_modified', $qb->createNamedParameter((string)$timestamp))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
		if ($status !== null) {
			$qb->set('device_status', $qb->createNamedParameter(mb_substr($status, 0, 32)));
		}
		if ($rating !== null) {
			$qb->set('device_rating', $qb->createNamedParameter($rating, IQueryBuilder::PARAM_INT));
		}
		$qb->executeStatement();

		$current = $this->progress->getProgress($userId, (int)$book['id']);
		if ($canonicalStatus !== null && ($current === null || $timestamp >= (int)$current['updatedAt'])) {
			$locator = $current['locator'] ?? ['kind' => 'koreader', 'fileId' => (int)$book['fileId'], 'progression' => (float)($row['percentage'] ?? 0)];
			try {
				$this->progress->saveProgress($userId, (int)$book['id'], $locator, $current['percent'] ?? null, $canonicalStatus, 'koreader', $current['version'] ?? null, true, 'koreader-state:' . $book['id'] . ':' . $timestamp);
			} catch (ConflictException) {
				// A newer canonical write won; the device state stays recorded.
			}
		}
		if ($rating !== null && ($current === null || $timestamp >= (int)$current['updatedAt'])) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::USER_BOOKS)
				->set('rating', $qb->createNamedParameter($rating > 0 ? $rating : null, $rating > 0 ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
		}
		return ['document' => $document, 'status' => $status, 'rating' => $rating, 'timestamp' => $timestamp];
	}

	/** @return array<string,mixed> */
	public function getState(string $userId, string $documentHash): array
	{
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$current = $this->progress->getProgress($userId, (int)$book['id']);
		return [
			'document' => $documentHash,
			'status' => $current['status'] ?? ($row['device_status'] ?? ''),
			'rating' => $book['rating'],
			'percentage' => $row['percentage'] !== null ? (float)$row['percentage'] : null,
			'stale' => (int)$row['stale'] === 1,
			'bookId' => (int)$book['id'],
			'title' => (string)$book['title'],
		];
	}

	// ---------------------------------------------------------- highlights

	/** @return list<array<string,mixed>> */
	public function listHighlights(string $userId, string $documentHash): array
	{
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$items = [];
		foreach ($this->annotations->listForBook($userId, (int)$book['id']) as $annotation) {
			$items[] = [
				'uuid' => (string)$annotation['uuid'],
				'kind' => (string)$annotation['kind'],
				'color' => $annotation['color'],
				'style' => $annotation['style'] ?? null,
				'locator' => $annotation['locator'],
				'text' => $annotation['quote'],
				'note' => $annotation['note'],
				'approximate' => (bool)($annotation['approximate'] ?? false),
				'updatedAt' => (int)$annotation['updatedAt'],
			];
		}
		return $items;
	}

	/**
	 * @param array<string,mixed> $device
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function pushHighlights(string $userId, array $device, array $payload): array
	{
		$document = is_scalar($payload['document'] ?? null) ? (string)$payload['document'] : '';
		$resolved = $this->resolveDocument($userId, $document, $payload);
		$book = $resolved['book'];
		$incoming = is_array($payload['highlights'] ?? null) ? $payload['highlights'] : [$payload];
		$items = [];
		foreach ($incoming as $highlight) {
			if (!is_array($highlight) || !isset($highlight['uuid'])) {
				continue;
			}
			$items[] = [
				'uuid' => (string)$highlight['uuid'],
				'op' => !empty($highlight['deleted']) ? 'delete' : 'upsert',
				'kind' => is_scalar($highlight['kind'] ?? null) ? (string)$highlight['kind'] : 'highlight',
				'color' => is_scalar($highlight['color'] ?? null) ? (string)$highlight['color'] : null,
				'locator' => is_array($highlight['locator'] ?? null) ? $highlight['locator'] : ['kind' => 'koreader', 'fileId' => (int)$book['fileId'], 'fragment' => is_scalar($highlight['progress'] ?? null) ? (string)$highlight['progress'] : null],
				'quote' => is_scalar($highlight['text'] ?? null) ? (string)$highlight['text'] : null,
				'note' => is_scalar($highlight['note'] ?? null) ? (string)$highlight['note'] : null,
				'source' => 'koreader',
				'baseUpdatedAt' => is_numeric($highlight['baseUpdatedAt'] ?? null) ? (int)$highlight['baseUpdatedAt'] : null,
			];
		}
		$result = $this->annotations->batch($userId, (int)$book['id'], $items);
		foreach ($result['results'] as $entry) {
			if (($entry['status'] ?? '') === 'deleted' && isset($entry['uuid'])) {
				$this->addPending($userId, (int)$device['id'], (string)$entry['uuid']);
			}
		}
		return ['document' => $document, 'results' => $result['results']];
	}

	/** @return array{deleted:bool} */
	public function deleteHighlight(string $userId, array $device, string $documentHash, string $uuid): array
	{
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$result = $this->annotations->batch($userId, (int)$book['id'], [['uuid' => $uuid, 'op' => 'delete']]);
		$this->addPending($userId, (int)$device['id'], $uuid);
		return ['deleted' => ($result['results'][0]['status'] ?? '') === 'deleted'];
	}

	/** @return list<array{uuid:string,deletedAt:int}> */
	public function pendingDeletes(string $userId, array $device, string $documentHash): array
	{
		$row = $this->stateByDocument($userId, $documentHash);
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		$since = (int)($device['last_sync_at'] ?? 0);
		// Server-side deletes since the device's last sync become pending.
		$qb = $this->db->getQueryBuilder();
		$qb->select('uuid', 'deleted_at')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('deleted_at'))
			->andWhere($qb->expr()->gt('deleted_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		foreach ($result->fetchAll() as $deleted) {
			if (is_string($deleted['uuid']) && $deleted['uuid'] !== '') {
				$this->addPending($userId, (int)$device['id'], $deleted['uuid']);
			}
		}
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('annotation_uuid', 'deleted_at')->from(Schema::KOREADER_PENDING)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('device_id', $qb->createNamedParameter((int)$device['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('acked_at'));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $pending) {
			$out[] = ['uuid' => (string)$pending['annotation_uuid'], 'deletedAt' => (int)$pending['deleted_at']];
		}
		$result->closeCursor();
		return $out;
	}

	/** @param list<string> $uuids */
	public function ackPending(string $userId, array $device, array $uuids): int
	{
		if ($uuids === []) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		return $qb->update(Schema::KOREADER_PENDING)
			->set('acked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('device_id', $qb->createNamedParameter((int)$device['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('annotation_uuid', $qb->createNamedParameter($uuids, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNull('acked_at'))
			->executeStatement();
	}

	private function addPending(string $userId, int $deviceId, string $uuid): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::KOREADER_PENDING)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'device_id' => $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT),
				'annotation_uuid' => $qb->createNamedParameter(mb_substr($uuid, 0, 64)),
				'deleted_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
		}
	}

	// -------------------------------------------------------------- summary

	/** @return array<string,mixed> */
	public function summary(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('stale', $qb->func()->count('id', 'rows'))->from(Schema::KOREADER_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->groupBy('stale');
		$result = $qb->executeQuery();
		$stale = 0;
		$matched = 0;
		foreach ($result->fetchAll() as $row) {
			$matched += (int)$row['rows'];
			if ((int)$row['stale'] === 1) {
				$stale += (int)$row['rows'];
			}
		}
		$result->closeCursor();
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'rows'))->from(Schema::KOREADER_PENDING)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('acked_at'));
		$result = $qb->executeQuery();
		$pending = (int)$result->fetchOne();
		$result->closeCursor();
		return ['matchedBooks' => $matched, 'staleBooks' => $stale, 'pendingDeletes' => $pending];
	}

	public function deleteAllForUser(string $userId): void
	{
		foreach ([Schema::KOREADER_STATE, Schema::KOREADER_PENDING, Schema::KOREADER_DEVICES] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
		}
	}

	// -------------------------------------------------------------- helpers

	/**
	 * @param array<string,mixed> $payload
	 * @return array{book:array<string,mixed>,state:array<string,mixed>}
	 */
	private function resolveDocument(string $userId, string $document, array $payload): array
	{
		$row = $document !== '' ? $this->stateByDocument($userId, $document) : null;
		if ($row === null && is_numeric($payload['bookId'] ?? null)) {
			$book = $this->books->getBook($userId, (int)$payload['bookId']);
			$document = $document !== '' ? $document : hash('md5', 'bookcheck:' . $book['id']);
			$this->upsertState($userId, null, $book, $document, $this->currentEtag($userId, $book));
			$row = $this->stateByDocument($userId, $document);
		}
		if ($row === null) {
			throw new NotFoundException();
		}
		$book = $this->books->getBook($userId, (int)$row['book_id']);
		return ['book' => $book, 'state' => $row];
	}

	/** @param array<string,mixed> $book */
	private function currentEtag(string $userId, array $book): string
	{
		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		return (string)$file->getEtag();
	}

	/** @return array<string,mixed>|null */
	private function stateByDocument(string $userId, string $document): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOREADER_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('document_hash', $qb->createNamedParameter($document)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @param array<string,mixed> $book */
	private function upsertState(string $userId, ?int $deviceId, array $book, string $document, string $etag): void
	{
		$existing = $this->stateByDocument($userId, $document);
		if ($existing !== null) {
			if ((int)$existing['book_id'] !== (int)$book['id']) {
				throw new NotFoundException();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::KOREADER_STATE)
				->set('device_id', $qb->createNamedParameter($deviceId, $deviceId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
				->set('last_sync_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
			if ($etag !== '') {
				// A fresh download re-baselines the etag and clears staleness.
				$qb->set('etag_at_sync', $qb->createNamedParameter($etag))
					->set('stale', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
			}
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::KOREADER_STATE)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'device_id' => $qb->createNamedParameter($deviceId, $deviceId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'book_id' => $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$book['fileId'], IQueryBuilder::PARAM_INT),
			'document_hash' => $qb->createNamedParameter($document),
			'etag_at_sync' => $qb->createNamedParameter($etag),
			'last_sync_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/** @param array<string,mixed> $book */
	private function storeDeviceProgress(string $userId, int $deviceId, array $book, string $document, string $progress, float $percentage, ?string $deviceStatus, ?int $deviceRating, int $timestamp, bool $stale): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::KOREADER_STATE)
			->set('device_id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT))
			->set('progress', $qb->createNamedParameter(json_encode(['kind' => 'koreader', 'fileId' => (int)$book['fileId'], 'fragment' => $progress])))
			->set('percentage', $qb->createNamedParameter($percentage))
			->set('device_modified', $qb->createNamedParameter((string)$timestamp))
			->set('stale', $qb->createNamedParameter($stale ? 1 : 0, IQueryBuilder::PARAM_INT))
			->set('last_sync_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('document_hash', $qb->createNamedParameter($document)));
		if ($deviceStatus !== null) {
			$qb->set('device_status', $qb->createNamedParameter(mb_substr($deviceStatus, 0, 32)));
		}
		if ($deviceRating !== null) {
			$qb->set('device_rating', $qb->createNamedParameter($deviceRating, IQueryBuilder::PARAM_INT));
		}
		$qb->executeStatement();
	}

	/** @return array<string,mixed> */
	private function deviceRow(string $userId, int $deviceId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOREADER_DEVICES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function serializeDevice(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'pluginVersion' => $row['plugin_version'] ?? null,
			'createdAt' => (int)$row['created_at'],
			'lastSeenAt' => $row['last_seen_at'] !== null ? (int)$row['last_seen_at'] : null,
			'lastSyncAt' => $row['last_sync_at'] !== null ? (int)$row['last_sync_at'] : null,
			'revoked' => $row['revoked_at'] !== null,
		];
	}

	/** @return array<string,mixed>|list<mixed> */
	private function decodeJson(mixed $raw): array
	{
		if (!is_string($raw) || $raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}
}
