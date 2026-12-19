<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\LocatorCodec;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * FM-07: canonical per-user reading state with CAS updates and explicit
 * conflict payloads (never silent last-write-wins).
 */
class ProgressService
{
	public const DEFAULT_READING_THRESHOLD = 1.0;
	public const DEFAULT_FINISHED_THRESHOLD = 95.0;
	public const SESSION_GAP_SECONDS = 1800; // 30 min splits a session
	public const MIN_SESSION_SECONDS = 10;   // shorter activity is ignored

	/** @var list<string> */

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private LocatorCodec $locatorCodec,
		private IConfig $config,
	) {
	}

	/** @return array<string,mixed>|null */
	public function getProgress(string $userId, int $bookId): ?array
	{
		$this->books->getBook($userId, $bookId); // ownership/access to row
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::PROGRESS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalize($row);
	}

	/**
	 * @param array<string,mixed> $locator
	 * @return array<string,mixed>
	 * @throws ConflictException on stale/missing base revision
	 * @throws ValidationException on an invalid locator
	 */
	public function saveProgress(string $userId, int $bookId, array $locator, ?float $percent, string $status, ?string $client, ?int $baseVersion, bool $manualStatus = false): array
	{
		$book = $this->books->getBook($userId, $bookId);
		try {
			$locator = $this->locatorCodec->normalize($locator);
		} catch (\InvalidArgumentException) {
			throw new ValidationException('This reading position could not be saved.', ['locator' => 'invalid']);
		}
		$now = time();
		$current = $this->getProgress($userId, $bookId);
		$percent = $percent !== null ? max(0.0, min(100.0, $percent)) : null;
		$locatorJson = json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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
			])->executeStatement();
		} catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
			// Concurrent first write: re-read and require an explicit CAS retry.
			$fresh = $this->getProgress($userId, $bookId);
			throw new ConflictException('Progress changed on another device.', [
				'code' => 'sync_conflict',
				'server' => $fresh,
			]);
		}
		$this->touchSession($userId, $bookId, $client, $now);
		$this->syncBookStatus($userId, $bookId, $newStatus);
		return $this->getProgress($userId, $bookId) ?? [];
	}

	/**
	 * Keep the library-facing status column identical to the reading status.
	 * bkc_user_books.status is what list/card queries read; without this the
	 * library says "Unread" for a book the reader is 40% through.
	 */
	private function syncBookStatus(string $userId, int $bookId, string $status): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('status', $qb->createNamedParameter($status))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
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
			->andWhere($qb->expr()->notIn('p.status', $qb->createNamedParameter(['read', 'abandoned'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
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
	 *
	 * @param array<string,mixed>|null $current
	 */
	private function resolveStatus(?array $current, string $requested, ?float $percent, bool $manualStatus = false): string
	{
		$requested = strtolower(trim($requested));
		$requested = in_array($requested, \OCA\BookCheck\Util\ReadingStatus::ALL, true) ? $requested : 'reading';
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
	 * Sessions: activity within 30 minutes extends the open session; a longer
	 * gap closes it and starts a new one; anything under 10 seconds is ignored.
	 */
	private function touchSession(string $userId, int $bookId, ?string $client, int $now): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::SESSIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('started_at', 'DESC')->setMaxResults(1);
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
	private function normalize(array $row): array
	{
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
