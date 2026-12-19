<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ProgressMerge;
use OCA\BookCheck\Util\WorkKey;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-04: merge duplicate book records of one user.
 *
 * One-way door: the dropped record is deleted from BookCheck. Nextcloud Files
 * are never touched, and everything that carries user value (formats, notes,
 * tombstones, progress, sessions, conversion history, requests, collection
 * membership, cross-app references) is re-pointed or reconciled first inside
 * one DB transaction.
 *
 * Both the preview and the merge are owner-scoped through BookService, so a
 * foreign id collapses to the same 404 as a missing one.
 */
class MergeService
{
	public const MAX_DROPS = 20;

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private ProgressMerge $progressMerge,
		private WorkKey $workKey,
		private AuditService $audit,
	) {
	}

	/**
	 * Read-only summary of what a merge would move. Never writes.
	 *
	 * @param list<int> $dropIds
	 * @return array<string,mixed>
	 */
	public function preview(string $userId, int $keepId, array $dropIds): array
	{
		$keep = $this->books->getBook($userId, $keepId);
		$dropIds = $this->normalizeDropIds($keepId, $dropIds);
		$records = [];
		$totals = $this->emptyTotals();
		foreach ($dropIds as $dropId) {
			$drop = $this->books->getBook($userId, $dropId);
			$record = $this->describePair($userId, $keep, $drop);
			$records[] = $record;
			foreach ($totals as $key => $value) {
				$totals[$key] = is_array($value) ? array_merge($value, $record['moves'][$key] ?? []) : $value + (int)($record['moves'][$key] ?? 0);
			}
		}
		return ['keep' => $this->bookBrief($keep), 'records' => $records, 'totals' => $totals];
	}

	/**
	 * Execute the merge. All drops succeed or nothing is written.
	 *
	 * @param list<int> $dropIds
	 * @return array<string,mixed>
	 */
	public function merge(string $userId, int $keepId, array $dropIds): array
	{
		$keep = $this->books->getBook($userId, $keepId);
		$dropIds = $this->normalizeDropIds($keepId, $dropIds);
		$now = time();
		$merged = [];

		$this->db->beginTransaction();
		try {
			foreach ($dropIds as $dropId) {
				$drop = $this->books->getBook($userId, $dropId);
				$counts = [
					'filesMoved' => $this->mergeFiles($userId, $keep, $drop),
					'annotationsMoved' => $this->mergeAnnotations($userId, $keepId, $dropId),
					'tombstonesMoved' => $this->mergeTombstones($userId, $keepId, $dropId),
					'progressMerged' => $this->mergeProgress($userId, $keep, $drop, $now),
					'sessionsMoved' => $this->moveColumn(Schema::SESSIONS, $userId, $dropId, $keepId),
					'conversionJobsMoved' => $this->moveColumn(Schema::CONVERSION_JOBS, $userId, $dropId, $keepId),
					'requestsMoved' => $this->moveColumn(Schema::REQUESTS, $userId, $dropId, $keepId, false),
					'collectionItemsMoved' => $this->mergeCollectionItems($userId, $keep, $dropId),
					'externalRefsMoved' => $this->mergeExternalRefs($userId, $dropId, $keepId),
				];
				$this->deleteBookRow($userId, $dropId);
				$merged[] = ['dropBookId' => $dropId, 'title' => (string)$drop['title'], 'counts' => $counts];
			}
			$this->audit->log($userId, 'book.merged', 'book', (string)$keepId, ['dropped' => $dropIds]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		return ['keep' => $this->bookBrief($this->books->getBook($userId, $keepId)), 'merged' => $merged];
	}

	/* ---------------- preview ---------------- */

	/** @return array<string,mixed> */
	private function describePair(string $userId, array $keep, array $drop): array
	{
		$keepFiles = $this->fileRows($userId, (int)$keep['id']);
		$dropFiles = $this->fileRows($userId, (int)$drop['id']);
		$keepFileIds = array_map(static fn(array $r): int => (int)$r['file_id'], $keepFiles);
		$duplicateFiles = 0;
		$newFormats = [];
		$keepFormats = array_map(static fn(array $r): string => (string)$r['format'], $keepFiles);
		foreach ($dropFiles as $row) {
			if (in_array((int)$row['file_id'], $keepFileIds, true)) {
				$duplicateFiles++;
			} elseif (!in_array((string)$row['format'], $keepFormats, true)) {
				$newFormats[] = (string)$row['format'];
			}
		}

		$keepProgress = $this->progressRow($userId, (int)$keep['id']);
		$dropProgress = $this->progressRow($userId, (int)$drop['id']);
		$progress = null;
		if ($keepProgress !== null && $dropProgress !== null) {
			$merged = $this->progressMerge->merge($this->camelProgress($keepProgress), $this->camelProgress($dropProgress));
			$progress = [
				'action' => 'merge',
				'winner' => $merged['winner'],
				'keepPercent' => $keepProgress['percent'] !== null ? (float)$keepProgress['percent'] : null,
				'dropPercent' => $dropProgress['percent'] !== null ? (float)$dropProgress['percent'] : null,
				'resultPercent' => $merged['percent'],
				'resultStatus' => $merged['status'],
			];
		} elseif ($keepProgress !== null || $dropProgress !== null) {
			$only = $keepProgress ?? $dropProgress;
			$progress = [
				'action' => 'move',
				'winner' => $keepProgress !== null ? 'keep' : 'drop',
				'keepPercent' => $keepProgress !== null && $keepProgress['percent'] !== null ? (float)$keepProgress['percent'] : null,
				'dropPercent' => $dropProgress !== null && $dropProgress['percent'] !== null ? (float)$dropProgress['percent'] : null,
				'resultPercent' => $only['percent'] !== null ? (float)$only['percent'] : null,
				'resultStatus' => (string)$only['status'],
			];
		}

		$keepFingerprints = $this->annotationFingerprints($userId, (int)$keep['id']);
		$duplicateAnnotations = 0;
		foreach ($this->annotationFingerprints($userId, (int)$drop['id']) as $fingerprint) {
			if ($fingerprint !== '' && in_array($fingerprint, $keepFingerprints, true)) {
				$duplicateAnnotations++;
			}
		}

		$keepCollections = $this->collectionIds($userId, (int)$keep['id']);
		$dropCollections = $this->collectionIds($userId, (int)$drop['id']);
		$collectionCollisions = count(array_intersect($dropCollections, $keepCollections));

		return [
			'keep' => $this->bookBrief($keep),
			'drop' => $this->bookBrief($drop),
			'moves' => [
				'filesMoved' => count($dropFiles) - $duplicateFiles,
				'duplicateFiles' => $duplicateFiles,
				'newFormats' => array_values(array_unique($newFormats)),
				'annotationsMoved' => $this->count(Schema::ANNOTATIONS, $userId, (int)$drop['id']),
				'duplicateAnnotations' => $duplicateAnnotations,
				'tombstonesMoved' => $this->count(Schema::ANNOTATION_TOMBSTONES, $userId, (int)$drop['id']),
				'sessionsMoved' => $this->count(Schema::SESSIONS, $userId, (int)$drop['id']),
				'conversionJobsMoved' => $this->count(Schema::CONVERSION_JOBS, $userId, (int)$drop['id']),
				'requestsMoved' => $this->count(Schema::REQUESTS, $userId, (int)$drop['id'], false),
				'collectionItemsMoved' => count($dropCollections) - $collectionCollisions,
				'collectionCollisions' => $collectionCollisions,
				'externalRefsMoved' => $this->externalRefCount($userId, (int)$drop['id']),
			],
			'progress' => $progress,
		];
	}

	/** @return array<string,int|list<string>> */
	private function emptyTotals(): array
	{
		return [
			'filesMoved' => 0, 'duplicateFiles' => 0, 'newFormats' => [],
			'annotationsMoved' => 0, 'duplicateAnnotations' => 0, 'tombstonesMoved' => 0,
			'sessionsMoved' => 0, 'conversionJobsMoved' => 0, 'requestsMoved' => 0,
			'collectionItemsMoved' => 0, 'collectionCollisions' => 0, 'externalRefsMoved' => 0,
		];
	}

	/** @return array<string,mixed> */
	private function bookBrief(array $book): array
	{
		return [
			'id' => (int)$book['id'],
			'title' => (string)$book['title'],
			'authors' => is_array($book['authors'] ?? null) ? $book['authors'] : [],
			'format' => (string)$book['format'],
			'status' => (string)$book['status'],
			'series' => $book['series'] ?? null,
			'seriesIndex' => $book['seriesIndex'] ?? null,
		];
	}

	/* ---------------- merge steps ---------------- */

	private function mergeFiles(string $userId, array $keep, array $drop): int
	{
		$keepId = (int)$keep['id'];
		$dropId = (int)$drop['id'];
		$keepFileIds = array_map(static fn(array $r): int => (int)$r['file_id'], $this->fileRows($userId, $keepId));
		$moved = 0;
		foreach ($this->fileRows($userId, $dropId) as $row) {
			$fileId = (int)$row['file_id'];
			if (in_array($fileId, $keepFileIds, true)) {
				$this->deleteById(Schema::BOOK_FILES, (int)$row['id']);
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::BOOK_FILES)->set('book_id', $qb->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			$qb->executeStatement();
			$keepFileIds[] = $fileId;
			$moved++;
		}
		$this->rebalancePrimary($userId, $keepId);
		return $moved;
	}

	private function rebalancePrimary(string $userId, int $bookId): void
	{
		$rows = $this->fileRows($userId, $bookId);
		if ($rows === []) {
			return;
		}
		$best = null;
		$bestScore = -1;
		foreach ($rows as $row) {
			$score = WorkKey::FORMAT_PRIORITY[strtolower((string)$row['format'])] ?? 0;
			if ((int)$row['is_primary'] === 1) {
				$score += 1; // keep the current primary on a tie
			}
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = (int)$row['id'];
			}
		}
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::BOOK_FILES)
				->set('is_primary', $qb->createNamedParameter($id === $best ? 1 : 0, IQueryBuilder::PARAM_INT))
				->set('role', $qb->createNamedParameter($id === $best ? 'primary' : ((string)$row['role'] === 'primary' ? 'alternate' : (string)$row['role'])))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			$qb->executeStatement();
		}
	}

	private function mergeAnnotations(string $userId, int $keepId, int $dropId): int
	{
		$existing = [];
		foreach ($this->annotationFingerprints($userId, $keepId) as $fingerprint) {
			if ($fingerprint !== '') {
				$existing[$fingerprint] = true;
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'source_fingerprint')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($dropId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$moved = 0;
		foreach ($rows as $row) {
			$fingerprint = trim((string)($row['source_fingerprint'] ?? ''));
			if ($fingerprint !== '' && isset($existing[$fingerprint])) {
				// Same clipping already lives on the surviving record.
				$this->deleteById(Schema::ANNOTATIONS, (int)$row['id']);
				continue;
			}
			$update = $this->db->getQueryBuilder();
			$update->update(Schema::ANNOTATIONS)->set('book_id', $update->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($update->expr()->eq('user_id', $update->createNamedParameter($userId)));
			$update->executeStatement();
			if ($fingerprint !== '') {
				$existing[$fingerprint] = true;
			}
			$moved++;
		}
		return $moved;
	}

	private function mergeTombstones(string $userId, int $keepId, int $dropId): int
	{
		$existing = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('annotation_id')->from(Schema::ANNOTATION_TOMBSTONES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($keepId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		foreach ($result->fetchAll() as $row) {
			$existing[(int)$row['annotation_id']] = true;
		}
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'annotation_id')->from(Schema::ANNOTATION_TOMBSTONES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($dropId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$moved = 0;
		foreach ($rows as $row) {
			if (isset($existing[(int)$row['annotation_id']])) {
				$this->deleteById(Schema::ANNOTATION_TOMBSTONES, (int)$row['id']);
				continue;
			}
			$update = $this->db->getQueryBuilder();
			$update->update(Schema::ANNOTATION_TOMBSTONES)->set('book_id', $update->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($update->expr()->eq('user_id', $update->createNamedParameter($userId)));
			$update->executeStatement();
			$existing[(int)$row['annotation_id']] = true;
			$moved++;
		}
		return $moved;
	}

	private function mergeProgress(string $userId, array $keep, array $drop, int $now): string
	{
		$keepId = (int)$keep['id'];
		$dropId = (int)$drop['id'];
		$keepProgress = $this->progressRow($userId, $keepId);
		$dropProgress = $this->progressRow($userId, $dropId);
		if ($dropProgress === null) {
			return 'none';
		}
		if ($keepProgress === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::PROGRESS)
				->set('book_id', $qb->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
				->set('file_id', $qb->createNamedParameter((int)$keep['fileId'], IQueryBuilder::PARAM_INT))
				->set('format', $qb->createNamedParameter((string)$keep['format']))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$dropProgress['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			$qb->executeStatement();
			$this->syncBookStatus($userId, $keepId, (string)$dropProgress['status']);
			return 'moved';
		}

		$merged = $this->progressMerge->merge($this->camelProgress($keepProgress), $this->camelProgress($dropProgress));
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::PROGRESS)
			->set('locator_json', $qb->createNamedParameter($merged['locator'] !== null ? json_encode($merged['locator'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null))
			->set('furthest_locator_json', $qb->createNamedParameter($merged['furthestLocator'] !== null ? json_encode($merged['furthestLocator'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null))
			->set('percent', $qb->createNamedParameter($merged['percent']))
			->set('furthest_percent', $qb->createNamedParameter($merged['furthestPercent']))
			->set('status', $qb->createNamedParameter($merged['status']))
			->set('started_at', $qb->createNamedParameter($merged['startedAt'], IQueryBuilder::PARAM_INT))
			->set('finished_at', $qb->createNamedParameter($merged['finishedAt'], IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('version', $qb->createNamedParameter(max((int)$keepProgress['version'], (int)$dropProgress['version']) + 1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$keepProgress['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		$this->deleteById(Schema::PROGRESS, (int)$dropProgress['id']);
		$this->syncBookStatus($userId, $keepId, $merged['status']);
		return 'merged';
	}

	private function syncBookStatus(string $userId, int $bookId, string $status): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)->set('status', $qb->createNamedParameter($status))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	private function mergeCollectionItems(string $userId, array $keep, int $dropId): int
	{
		$keepId = (int)$keep['id'];
		$keepCollections = $this->collectionIds($userId, $keepId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'collection_id')->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('book_id', $qb->createNamedParameter($dropId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$moved = 0;
		foreach ($rows as $row) {
			$collectionId = (int)$row['collection_id'];
			if (in_array($collectionId, $keepCollections, true)) {
				$this->deleteById(Schema::COLLECTION_ITEMS, (int)$row['id']);
				continue;
			}
			$position = $this->nextCollectionPosition($collectionId);
			$update = $this->db->getQueryBuilder();
			$update->update(Schema::COLLECTION_ITEMS)
				->set('book_id', $update->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
				->set('file_id', $update->createNamedParameter((int)$keep['fileId'], IQueryBuilder::PARAM_INT))
				->set('position', $update->createNamedParameter($position, IQueryBuilder::PARAM_INT))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
			$update->executeStatement();
			$keepCollections[] = $collectionId;
			$moved++;
		}
		return $moved;
	}

	private function nextCollectionPosition(int $collectionId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('position'))->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$max = $result->fetchOne();
		$result->closeCursor();
		return (int)$max + 1;
	}

	private function mergeExternalRefs(string $userId, int $dropId, int $keepId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::EXTERNAL_REFS)
			->set('scope_id', $qb->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope_type', $qb->createNamedParameter('book')))
			->andWhere($qb->expr()->eq('scope_id', $qb->createNamedParameter($dropId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeStatement();
	}

	private function moveColumn(string $table, string $userId, int $fromId, int $toId, bool $userScoped = true): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($table)->set('book_id', $qb->createNamedParameter($toId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('book_id', $qb->createNamedParameter($fromId, IQueryBuilder::PARAM_INT)));
		if ($userScoped) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		return (int)$qb->executeStatement();
	}

	private function deleteBookRow(string $userId, int $bookId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::USER_BOOKS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	private function deleteById(string $table, int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/* ---------------- reads ---------------- */

	/** @return list<array<string,mixed>> */
	private function fileRows(string $userId, int $bookId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::BOOK_FILES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	/** @return array<string,mixed>|null */
	private function progressRow(string $userId, int $bookId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::PROGRESS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @return array<string,mixed> */
	private function camelProgress(array $row): array
	{
		return [
			'percent' => $row['percent'] !== null ? (float)$row['percent'] : null,
			'locator' => $this->decode($row['locator_json'] ?? null),
			'furthestPercent' => $row['furthest_percent'] !== null ? (float)$row['furthest_percent'] : null,
			'furthestLocator' => $this->decode($row['furthest_locator_json'] ?? null),
			'status' => (string)$row['status'],
			'startedAt' => $row['started_at'] !== null ? (int)$row['started_at'] : null,
			'finishedAt' => $row['finished_at'] !== null ? (int)$row['finished_at'] : null,
			'updatedAt' => (int)$row['updated_at'],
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

	/** @return list<string> */
	private function annotationFingerprints(string $userId, int $bookId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('source_fingerprint')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[] = trim((string)($row['source_fingerprint'] ?? ''));
		}
		$result->closeCursor();
		return $out;
	}

	/** @return list<int> */
	private function collectionIds(string $userId, int $bookId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('collection_id')->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[] = (int)$row['collection_id'];
		}
		$result->closeCursor();
		return $out;
	}

	private function count(string $table, string $userId, int $bookId, bool $userScoped = true): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		if ($userScoped) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private function externalRefCount(string $userId, int $bookId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::EXTERNAL_REFS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope_type', $qb->createNamedParameter('book')))
			->andWhere($qb->expr()->eq('scope_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * @param list<int|string> $dropIds
	 * @return list<int>
	 */
	private function normalizeDropIds(int $keepId, array $dropIds): array
	{
		$out = [];
		foreach ($dropIds as $raw) {
			$id = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int)$raw : 0);
			if ($id > 0 && $id !== $keepId && !in_array($id, $out, true)) {
				$out[] = $id;
			}
		}
		if ($out === []) {
			throw new ValidationException('Choose at least one duplicate record to merge.', ['dropBookIds' => 'required']);
		}
		if (count($out) > self::MAX_DROPS) {
			throw new ValidationException('Merge at most ' . self::MAX_DROPS . ' records at once.', ['dropBookIds' => 'too_many']);
		}
		return $out;
	}
}
