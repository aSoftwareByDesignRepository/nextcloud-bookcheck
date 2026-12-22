<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Flow\FlowEvents;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\LocatorCodec;
use OCA\BookCheck\Util\ReadingStatus;
use OCA\BookCheck\Util\SyncCursor;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * FM-07: canonical per-user reading state with CAS updates and explicit
 * conflict payloads (never silent last-write-wins), an idempotent offline
 * queue, and a cursor-based sync delta.
 */
class ProgressService
{
	public const DEFAULT_READING_THRESHOLD = 1.0;
	public const DEFAULT_FINISHED_THRESHOLD = 95.0;
	public const SESSION_GAP_SECONDS = 1800; // 30 min splits a session
	public const MIN_SESSION_SECONDS = 10;   // shorter activity is ignored
	public const IDEMPOTENCY_TTL_SECONDS = 300;
	private const SYNC_PAGE_LIMIT = 500;

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private LocatorCodec $locatorCodec,
		private IConfig $config,
		private CollectionAccessService $collectionAccess,
		private FlowEvents $flowEvents,
	) {
	}

	/** @return array<string,mixed>|null */
	public function getProgress(string $userId, int $bookId): ?array
	{
		$book = $this->books->getBook($userId, $bookId); // ownership/access to row
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::PROGRESS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalize($row, $book['etag'] ?? null);
	}

	/**
	 * @param array<string,mixed> $locator
	 * @return array<string,mixed>
	 * @throws ConflictException on stale/missing base revision
	 * @throws ValidationException on an invalid locator
	 */
	public function saveProgress(string $userId, int $bookId, array $locator, ?float $percent, string $status, ?string $client, ?int $baseVersion, bool $manualStatus = false, ?string $idempotencyKey = null): array
	{
		$book = $this->books->getBook($userId, $bookId);
		// The key is scoped per book: a client reusing an event key for another
		// book must never receive that book's stored response.
		return $this->withIdempotency($userId, 'progress:' . $bookId, $idempotencyKey, function () use ($userId, $book, $bookId, $locator, $percent, $status, $client, $baseVersion, $manualStatus): array {
			return $this->applyProgress($userId, $book, $bookId, $locator, $percent, $status, $client, $baseVersion, $manualStatus);
		});
	}

	/**
	 * @param array<string,mixed> $book
	 * @param array<string,mixed> $locator
	 * @return array<string,mixed>
	 */
	private function applyProgress(string $userId, array $book, int $bookId, array $locator, ?float $percent, string $status, ?string $client, ?int $baseVersion, bool $manualStatus): array
	{
		try {
			$locator = $this->locatorCodec->normalize($locator);
		} catch (\InvalidArgumentException) {
			throw new ValidationException('This reading position could not be saved.', ['locator' => 'invalid']);
		}
		$now = time();
		$current = $this->getProgress($userId, $bookId);
		$percent = $percent !== null ? max(0.0, min(100.0, $percent)) : null;
		$locatorJson = json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$sourceEtag = isset($book['etag']) && $book['etag'] !== null ? mb_substr((string)$book['etag'], 0, 64) : null;

		if ($current !== null) {
			$currentVersion = (int)$current['version'];
			// INV-7: an update without a base revision fails closed instead of
			// silently overwriting another device's newer position.
			if ($baseVersion === null) {
				throw new ConflictException('Progress changed on another device.', [
					'code' => 'revision_required',
					'server' => $current,
				]);
			}
			if ($baseVersion !== $currentVersion) {
				throw new ConflictException('Progress changed on another device.', [
					'code' => 'sync_conflict',
					'server' => $current,
				]);
			}

			$newStatus = $this->resolveStatus($current, $status, $percent, $manualStatus);
			$startedAt = $current['startedAt'] ?? null;
			$finishedAt = $current['finishedAt'] ?? null;
			if ($startedAt === null && ($newStatus === 'reading' || $newStatus === 'rereading' || $newStatus === 'read')) {
				$startedAt = $now;
			}
			if ($finishedAt === null && $newStatus === 'read') {
				$finishedAt = $now;
			}

			[$furthestLocator, $furthestPercent] = $this->nextFurthest($current, $locatorJson, $percent);

			$newVersion = $currentVersion + 1;
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::PROGRESS)
				->set('locator_json', $qb->createNamedParameter($locatorJson))
				->set('furthest_locator_json', $qb->createNamedParameter($furthestLocator))
				->set('furthest_percent', $qb->createNamedParameter($furthestPercent))
				->set('percent', $qb->createNamedParameter($percent))
				->set('status', $qb->createNamedParameter($newStatus))
				->set('client', $qb->createNamedParameter($client))
				->set('started_at', $qb->createNamedParameter($startedAt, IQueryBuilder::PARAM_INT))
				->set('finished_at', $qb->createNamedParameter($finishedAt, IQueryBuilder::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->set('version', $qb->createNamedParameter($newVersion, IQueryBuilder::PARAM_INT))
				->set('source_etag', $qb->createNamedParameter($sourceEtag))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$current['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('version', $qb->createNamedParameter($currentVersion, IQueryBuilder::PARAM_INT)));
			$updated = $qb->executeStatement();
			if ($updated === 0) {
				$fresh = $this->getProgress($userId, $bookId);
				throw new ConflictException('Progress changed on another device.', [
					'code' => 'sync_conflict',
					'server' => $fresh,
				]);
			}
			$this->touchSession($userId, $bookId, $client, $now);
			$this->syncBookStatus($userId, $bookId, $newStatus);
			if ($newStatus === 'read' && (string)$current['status'] !== 'read') {
				$this->flowEvents->bookFinished($userId, $bookId);
			}
			return $this->getProgress($userId, $bookId) ?? $current;
		}

		$newStatus = $this->resolveStatus(null, $status, $percent, $manualStatus);
		$startedAt = ($percent !== null && $percent > 0) || $newStatus !== 'unread' ? $now : null;
		$finishedAt = $newStatus === 'read' ? $now : null;
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::PROGRESS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'file_id' => $qb->createNamedParameter((int)$book['fileId'], IQueryBuilder::PARAM_INT),
				'format' => $qb->createNamedParameter((string)$book['format']),
				'locator_json' => $qb->createNamedParameter($locatorJson),
				'furthest_locator_json' => $qb->createNamedParameter($locatorJson),
				'percent' => $qb->createNamedParameter($percent),
				'furthest_percent' => $qb->createNamedParameter($percent),
				'status' => $qb->createNamedParameter($newStatus),
				'client' => $qb->createNamedParameter($client),
				'started_at' => $qb->createNamedParameter($startedAt, IQueryBuilder::PARAM_INT),
				'finished_at' => $qb->createNamedParameter($finishedAt, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'version' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'source_etag' => $qb->createNamedParameter($sourceEtag),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Concurrent first write: re-read and require an explicit CAS retry.
			$fresh = $this->getProgress($userId, $bookId);
			throw new ConflictException('Progress changed on another device.', [
				'code' => 'sync_conflict',
				'server' => $fresh,
			]);
		}
		$this->touchSession($userId, $bookId, $client, $now);
		$this->syncBookStatus($userId, $bookId, $newStatus);
		if ($newStatus === 'read') {
			$this->flowEvents->bookFinished($userId, $bookId);
		}
		return $this->getProgress($userId, $bookId) ?? [];
	}

	/**
	 * Offline queue exactly-once: a retry with the same device event key
	 * returns the stored response instead of bumping the revision twice.
	 *
	 * @template T of array
	 * @param callable():T $fn
	 * @return T
	 */
	private function withIdempotency(string $userId, string $scope, ?string $rawKey, callable $fn): array
	{
		$key = $rawKey === null ? '' : mb_substr(preg_replace('/[^A-Za-z0-9._:-]/', '', $rawKey) ?? '', 0, 128);
		if ($key === '') {
			return $fn();
		}
		$now = time();
		$existing = $this->findIdempotency($userId, $scope, $key);
		if ($existing !== null) {
			if ($existing['response_json'] !== null) {
				$decoded = json_decode((string)$existing['response_json'], true);
				return is_array($decoded) ? $decoded : [];
			}
			if ($now - (int)$existing['created_at'] < self::IDEMPOTENCY_TTL_SECONDS) {
				throw new ConflictException('This request is already being processed.', ['code' => 'idempotency_in_progress']);
			}
			$this->deleteIdempotency((int)$existing['id']);
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::IDEMPOTENCY)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'scope' => $qb->createNamedParameter($scope),
				'idem_key' => $qb->createNamedParameter($key),
				'response_json' => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			$existing = $this->findIdempotency($userId, $scope, $key);
			if ($existing !== null && $existing['response_json'] !== null) {
				$decoded = json_decode((string)$existing['response_json'], true);
				return is_array($decoded) ? $decoded : [];
			}
			throw new ConflictException('This request is already being processed.', ['code' => 'idempotency_in_progress']);
		}

		try {
			$result = $fn();
		} catch (\Throwable $e) {
			// A conflict/validation failure must not poison the key: the client
			// retries with the same event after resolving the conflict.
			$this->deleteIdempotencyByKey($userId, $scope, $key);
			throw $e;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::IDEMPOTENCY)
			->set('response_json', $qb->createNamedParameter((string)json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('idem_key', $qb->createNamedParameter($key)))
			->executeStatement();
		return $result;
	}

	/** @return array<string,mixed>|null */
	private function findIdempotency(string $userId, string $scope, string $key): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::IDEMPOTENCY)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('idem_key', $qb->createNamedParameter($key)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function deleteIdempotency(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::IDEMPOTENCY)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function deleteIdempotencyByKey(string $userId, string $scope, string $key): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::IDEMPOTENCY)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('idem_key', $qb->createNamedParameter($key)))
			->executeStatement();
	}

	/**
	 * FM-07 sync delta. At-least-once: the cursor never skips a row, so the
	 * client may see a row twice and reconciles by id/version.
	 *
	 * @return array<string,mixed>
	 */
	public function syncDelta(string $userId, ?string $cursorRaw, int $limit = self::SYNC_PAGE_LIMIT): array
	{
		$limit = max(1, min(1000, $limit));
		$cursor = SyncCursor::decode($cursorRaw);
		$maxima = [];

		[$books, $maxima['u']] = $this->deltaRows(
			Schema::USER_BOOKS, 'u', 'user_id', $userId, $cursor, $limit,
			['id', 'title', 'status', 'hidden', 'updated_at'],
		);
		[$progress, $maxima['p']] = $this->deltaRows(
			Schema::PROGRESS, 'p', 'user_id', $userId, $cursor, $limit,
			['id', 'book_id', 'file_id', 'format', 'locator_json', 'furthest_locator_json', 'percent', 'furthest_percent', 'status', 'client', 'started_at', 'finished_at', 'updated_at', 'version', 'source_etag'],
		);
		[$annotations, $maxima['a']] = $this->deltaRows(
			Schema::ANNOTATIONS, 'a', 'user_id', $userId, $cursor, $limit,
			['id', 'book_id', 'uuid', 'kind', 'color', 'source', 'approximate', 'created_at', 'updated_at', 'deleted_at'],
		);

		$collections = [];
		$collectionMaxUpdated = 0;
		$collectionLastId = 0;
		foreach ($this->collectionAccess->readableCollections($userId) as $collection) {
			$updated = (int)$collection['updatedAt'];
			$id = (int)$collection['id'];
			if ($updated < $cursor['t'] || ($updated === $cursor['t'] && $id <= $cursor['c'])) {
				continue;
			}
			$collections[] = $collection;
			if ($updated > $collectionMaxUpdated) {
				$collectionMaxUpdated = $updated;
				$collectionLastId = $id;
			} elseif ($updated === $collectionMaxUpdated) {
				$collectionLastId = max($collectionLastId, $id);
			}
		}
		usort($collections, static fn(array $a, array $b): int => [$a['updatedAt'], $a['id']] <=> [$b['updatedAt'], $b['id']]);
		if (count($collections) > $limit) {
			$collections = array_slice($collections, 0, $limit);
			$last = $collections[count($collections) - 1];
			$collectionMaxUpdated = (int)$last['updatedAt'];
			$collectionLastId = (int)$last['id'];
		}
		$maxima['c'] = $collectionMaxUpdated > 0 ? ['updatedAt' => $collectionMaxUpdated, 'lastId' => $collectionLastId] : null;

		$next = SyncCursor::advance($cursor, $maxima);
		$hasMore = count($books) >= $limit || count($progress) >= $limit || count($annotations) >= $limit || count($collections) >= $limit;

		return [
			'cursor' => SyncCursor::encode($next),
			'hasMore' => $hasMore,
			'serverTime' => time(),
			'books' => array_map(fn(array $r): array => [
				'id' => (int)$r['id'],
				'title' => (string)$r['title'],
				'status' => (string)$r['status'],
				'hidden' => (int)$r['hidden'] === 1,
				'updatedAt' => (int)$r['updated_at'],
			], $books),
			'progress' => array_map(fn(array $r): array => $this->normalize($r), $progress),
			'annotations' => array_map(fn(array $r): array => [
				'id' => (int)$r['id'],
				'bookId' => (int)$r['book_id'],
				'uuid' => $r['uuid'] !== null ? (string)$r['uuid'] : null,
				'kind' => (string)$r['kind'],
				'color' => $r['color'] !== null ? (string)$r['color'] : null,
				'source' => (string)$r['source'],
				'approximate' => (int)$r['approximate'] === 1,
				'createdAt' => (int)$r['created_at'],
				'updatedAt' => (int)$r['updated_at'],
				'deletedAt' => $r['deleted_at'] !== null ? (int)$r['deleted_at'] : null,
			], $annotations),
			'collections' => $collections,
		];
	}

	/**
	 * @param array{t:int,u:int,p:int,a:int,c:int} $cursor
	 * @param list<string> $columns
	 * @return array{0:list<array<string,mixed>>,1:array{updatedAt:int,lastId:int}|null}
	 */
	private function deltaRows(string $table, string $entity, string $userColumn, string $userId, array $cursor, int $limit, array $columns): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)->from($table)
			->where($qb->expr()->eq($userColumn, $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->gt('updated_at', $qb->createNamedParameter($cursor['t'], IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX(
					$qb->expr()->eq('updated_at', $qb->createNamedParameter($cursor['t'], IQueryBuilder::PARAM_INT)),
					$qb->expr()->gt('id', $qb->createNamedParameter($cursor[$entity], IQueryBuilder::PARAM_INT)),
				),
			))
			->orderBy('updated_at', 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$maxUpdated = 0;
		$lastId = 0;
		foreach ($rows as $row) {
			$updated = (int)$row['updated_at'];
			$id = (int)$row['id'];
			if ($updated > $maxUpdated) {
				$maxUpdated = $updated;
				$lastId = $id;
			} elseif ($updated === $maxUpdated) {
				$lastId = max($lastId, $id);
			}
		}
		return [$rows, $maxUpdated > 0 ? ['updatedAt' => $maxUpdated, 'lastId' => $lastId] : null];
	}

	/**
	 * FM-07 progress export (own data only, documented locator format).
	 *
	 * @return array<string,mixed>
	 */
	public function exportProgress(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.*', 'b.title AS book_title')
			->from(Schema::PROGRESS, 'p')
			->innerJoin('p', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('p.book_id', 'b.id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)),
			))
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
			->orderBy('p.book_id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$entries = [];
		foreach ($rows as $row) {
			$n = $this->normalize($row);
			$entries[] = [
				'bookId' => $n['bookId'],
				'fileId' => $n['fileId'],
				'format' => $n['format'],
				'title' => (string)($row['book_title'] ?? ''),
				'locator' => $n['locator'],
				'furthestLocator' => $n['furthestLocator'],
				'percent' => $n['percent'],
				'furthestPercent' => $n['furthestPercent'],
				'status' => $n['status'],
				'client' => $n['client'],
				'startedAt' => $n['startedAt'],
				'finishedAt' => $n['finishedAt'],
				'updatedAt' => $n['updatedAt'],
				'version' => $n['version'],
				'sourceEtag' => $row['source_etag'] !== null ? (string)$row['source_etag'] : null,
			];
		}
		return ['version' => 1, 'exportedAt' => time(), 'entries' => $entries];
	}

	/**
	 * Round-trips exportProgress without ever overwriting newer server state.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{imported:int,skipped:int,reasons:array<string,int>}
	 */
	public function importProgress(string $userId, array $payload): array
	{
		if ((int)($payload['version'] ?? 0) !== 1 || !is_array($payload['entries'] ?? null)) {
			throw new ValidationException('This is not a BookCheck progress export.', ['payload' => 'invalid']);
		}
		$counts = ['imported' => 0, 'skipped' => 0, 'reasons' => []];
		$skip = static function (string $reason) use (&$counts): void {
			$counts['skipped']++;
			$counts['reasons'][$reason] = ($counts['reasons'][$reason] ?? 0) + 1;
		};
		foreach ($payload['entries'] as $entry) {
			if (!is_array($entry)) {
				$skip('invalid');
				continue;
			}
			$bookId = (int)($entry['bookId'] ?? 0);
			if ($bookId < 1) {
				$skip('invalid');
				continue;
			}
			try {
				$book = $this->books->getBook($userId, $bookId);
			} catch (NotFoundException) {
				$skip('book_not_found');
				continue;
			}
			if (isset($entry['fileId']) && (int)$entry['fileId'] !== (int)$book['fileId']) {
				$skip('file_mismatch');
				continue;
			}
			$locator = $entry['locator'] ?? null;
			if (!is_array($locator)) {
				$skip('invalid');
				continue;
			}
			$percent = isset($entry['percent']) && is_numeric($entry['percent']) ? (float)$entry['percent'] : null;
			$status = is_string($entry['status'] ?? null) ? (string)$entry['status'] : 'reading';
			$current = $this->getProgress($userId, $bookId);
			$entryVersion = (int)($entry['version'] ?? 1);
			if ($current !== null && (int)$current['version'] >= $entryVersion) {
				$skip('newer_server_state');
				continue;
			}
			try {
				$this->saveProgress(
					$userId,
					$bookId,
					$locator,
					$percent,
					$status,
					'import',
					$current !== null ? (int)$current['version'] : null,
					true,
				);
				$counts['imported']++;
			} catch (ConflictException) {
				$skip('conflict');
			} catch (ValidationException) {
				$skip('invalid');
			}
		}
		return $counts;
	}

	/**
	 * Keep the library-facing status column identical to the reading status.
	 * bkc_user_books.status is what list/card queries read; without this the
	 * library says "Unread" for a book the reader is 40% through.
	 */
	private function syncBookStatus(string $userId, int $bookId, string $status): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('status', $qb->createNamedParameter($status))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/**
	 * Recently read books for the dashboard widget (own rows only).
	 *
	 * @return list<array{bookId:int,title:string,percent:?float,updatedAt:int}>
	 */
	public function recentForDashboard(string $userId, int $limit = 7): array
	{
		$limit = max(1, min(10, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.book_id', 'p.percent', 'p.updated_at')->selectAlias('b.title', 'book_title')
			->from(Schema::PROGRESS, 'p')
			->innerJoin('p', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('p.book_id', 'b.id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)),
			))
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->notIn('p.status', $qb->createNamedParameter(['read', 'abandoned'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('p.updated_at', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[] = [
				'bookId' => (int)$row['book_id'],
				'title' => (string)($row['book_title'] ?? ''),
				'percent' => $row['percent'] !== null ? (float)$row['percent'] : null,
				'updatedAt' => (int)$row['updated_at'],
			];
		}
		return $out;
	}

	/**
	 * Status transitions: auto-advance unread→reading→read at thresholds, but
	 * never downgrade a manually chosen status from a stale device event.
	 */
	private function resolveStatus(?array $current, string $requested, ?float $percent, bool $manualStatus = false): string
	{
		$requested = strtolower(trim($requested));
		$requested = in_array($requested, ReadingStatus::ALL, true) ? $requested : 'reading';
		$reading = $this->threshold('reading_threshold_percent', self::DEFAULT_READING_THRESHOLD);
		$finished = $this->threshold('finished_threshold_percent', self::DEFAULT_FINISHED_THRESHOLD);
		if ($finished < $reading) {
			$finished = $reading;
		}

		if ($current === null) {
			if ($percent !== null && $percent >= $finished) {
				return 'read';
			}
			if ($percent !== null && $percent >= $reading && $percent > 0) {
				return $requested === 'unread' ? 'reading' : $requested;
			}
			return $requested;
		}

		$cur = (string)$current['status'];
		if ($manualStatus && $requested !== $cur) {
			// An explicit human choice in the UI always wins, including going
			// back from "finished" to "reading".
			return $requested;
		}
		if ($requested !== 'reading' && $requested !== $cur) {
			// Explicit manual choice always wins.
			return $requested;
		}
		if ($percent !== null && $percent >= $finished && in_array($cur, ['unread', 'reading', 'rereading'], true)) {
			return 'read';
		}
		if ($percent !== null && $percent >= $reading && $cur === 'unread') {
			return 'reading';
		}
		return $cur;
	}

	private function threshold(string $key, float $default): float
	{
		$raw = $this->config->getAppValue('bookcheck', $key, '');
		if ($raw === '' || !is_numeric($raw)) {
			return $default;
		}
		return max(0.0, min(100.0, (float)$raw));
	}

	/**
	 * Sessions: activity within 30 minutes extends the open session of the
	 * same source; a longer gap closes it and starts a new one; anything
	 * under 10 seconds is ignored. Keying by client keeps web/companion/
	 * KOReader minutes attributed to their source (AC-07-7).
	 */
	private function touchSession(string $userId, int $bookId, ?string $client, int $now): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::SESSIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		if ($client === null) {
			$qb->andWhere($qb->expr()->isNull('client'));
		} else {
			$qb->andWhere($qb->expr()->eq('client', $qb->createNamedParameter($client)));
		}
		$qb->orderBy('started_at', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		if ($row !== false) {
			$startedAt = (int)$row['started_at'];
			if (($now - $startedAt) <= self::SESSION_GAP_SECONDS) {
				$seconds = max(0, $now - $startedAt);
				if ($seconds < self::MIN_SESSION_SECONDS) {
					return; // too short to count; leave the session untouched
				}
				$qb = $this->db->getQueryBuilder();
				$qb->update(Schema::SESSIONS)
					->set('ended_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
					->set('seconds', $qb->createNamedParameter($seconds, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
				return;
			}
			// Gap > 30 min: close (or drop) the previous session.
			$seconds = max(0, (int)($row['ended_at'] ?? $startedAt) - $startedAt);
			$qb = $this->db->getQueryBuilder();
			if ($seconds < self::MIN_SESSION_SECONDS) {
				$qb->delete(Schema::SESSIONS)
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
			} else {
				$qb->update(Schema::SESSIONS)
					->set('seconds', $qb->createNamedParameter($seconds, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::SESSIONS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'client' => $qb->createNamedParameter($client),
			'started_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'ended_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'seconds' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/**
	 * Furthest progress only ever moves forward.
	 *
	 * @param array<string,mixed> $current
	 * @return array{0:?string,1:?float}
	 */
	private function nextFurthest(array $current, string $locatorJson, ?float $percent): array
	{
		$furthestPercent = $current['furthestPercent'] ?? null;
		$furthestLocator = null;
		if (isset($current['furthestLocator']) && is_array($current['furthestLocator'])) {
			$furthestLocator = json_encode($current['furthestLocator'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		if ($percent === null) {
			return [$furthestLocator, $furthestPercent];
		}
		if ($furthestPercent === null || $percent >= (float)$furthestPercent) {
			return [$locatorJson, $percent];
		}
		return [$furthestLocator, $furthestPercent];
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize(array $row, ?string $currentEtag = null): array
	{
		$sourceEtag = isset($row['source_etag']) && $row['source_etag'] !== null ? (string)$row['source_etag'] : null;
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'fileId' => (int)$row['file_id'],
			'format' => (string)$row['format'],
			'locator' => $this->decode($row['locator_json'] ?? null),
			'furthestLocator' => $this->decode($row['furthest_locator_json'] ?? null),
			'percent' => $row['percent'] !== null ? (float)$row['percent'] : null,
			'furthestPercent' => isset($row['furthest_percent']) && $row['furthest_percent'] !== null ? (float)$row['furthest_percent'] : null,
			'status' => (string)$row['status'],
			'client' => $row['client'] ?? null,
			'startedAt' => isset($row['started_at']) ? $row['started_at'] : null,
			'finishedAt' => isset($row['finished_at']) ? $row['finished_at'] : null,
			'updatedAt' => (int)$row['updated_at'],
			'version' => (int)$row['version'],
			'sourceEtag' => $sourceEtag,
			// AC-07-5: the file changed since this position was written; keep
			// the old locator for user review instead of pretending it maps.
			'sourceChanged' => $sourceEtag !== null && $currentEtag !== null && $sourceEtag !== (string)$currentEtag,
		];
	}

	/** @return array<string,mixed>|null */
	private function decode(mixed $json): ?array
	{
		if (!is_string($json) || $json === '') {
			return null;
		}
		$decoded = json_decode($json, true);
		return is_array($decoded) ? $decoded : null;
	}
}
