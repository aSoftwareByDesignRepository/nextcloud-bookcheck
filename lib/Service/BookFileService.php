<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-02/FM-04/FM-29: one book can have several linked format files
 * (EPUB + PDF of the same work, or a saved conversion copy).
 *
 * Rows are per user and hold no bytes; every content read still re-resolves
 * the file through FileAccessService. `role=derived-conversion` marks an
 * explicit saved conversion output that belongs to the same book.
 */
class BookFileService
{
	public const ROLE_PRIMARY = 'primary';
	public const ROLE_DERIVED = 'derived-conversion';

	public function __construct(private IDBConnection $db)
	{
	}

	/** @return list<array{fileId:int,format:string,role:string,isPrimary:bool,fingerprint:?string,addedAt:int}> */
	public function listForBook(string $userId, int $bookId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::BOOK_FILES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('is_primary', 'DESC')
			->addOrderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => [
			'fileId' => (int)$row['file_id'],
			'format' => (string)$row['format'],
			'role' => (string)$row['role'],
			'isPrimary' => (int)$row['is_primary'] === 1,
			'fingerprint' => $row['fingerprint'] !== null ? (string)$row['fingerprint'] : null,
			'addedAt' => (int)$row['added_at'],
		], $rows);
	}

	/** Idempotently link the scanned file and keep exactly one primary. */
	public function ensurePrimary(string $userId, int $bookId, int $fileId, string $format, ?string $etag = null): void
	{
		$fingerprint = $etag !== null && $etag !== '' ? mb_substr(hash('sha256', $etag), 0, 64) : null;
		$existing = $this->findRow($userId, $bookId, $fileId);
		if ($existing === null) {
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert(Schema::BOOK_FILES)->values([
					'user_id' => $qb->createNamedParameter($userId),
					'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
					'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
					'format' => $qb->createNamedParameter(mb_substr($format, 0, 16)),
					'role' => $qb->createNamedParameter(self::ROLE_PRIMARY),
					'is_primary' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
					'fingerprint' => $qb->createNamedParameter($fingerprint),
					'added_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				])->executeStatement();
			} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
				// Concurrent scan: row already exists.
			}
		} else {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::BOOK_FILES)
				->set('format', $qb->createNamedParameter(mb_substr($format, 0, 16)))
				->set('fingerprint', $qb->createNamedParameter($fingerprint))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		// Exactly one primary per book.
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::BOOK_FILES)
			->set('is_primary', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** Attach an explicit saved conversion output to the same book. */
	public function attachDerived(string $userId, int $bookId, int $fileId, string $format, ?string $fingerprint = null): void
	{
		if ($this->findRow($userId, $bookId, $fileId) !== null) {
			return; // idempotent
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::BOOK_FILES)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'format' => $qb->createNamedParameter(mb_substr($format, 0, 16)),
				'role' => $qb->createNamedParameter(self::ROLE_DERIVED),
				'is_primary' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'fingerprint' => $qb->createNamedParameter($fingerprint),
				'added_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Concurrent attach: idempotent.
		}
	}

	/**
	 * Bulk format map for list feeds (one query, no N+1).
	 *
	 * @param list<int> $bookIds
	 * @return array<int,list<array{fileId:int,format:string,role:string,isPrimary:bool,fingerprint:?string,addedAt:int}>>
	 */
	public function formatsForBooks(string $userId, array $bookIds): array
	{
		$bookIds = array_values(array_unique(array_filter(array_map('intval', $bookIds), static fn(int $id): bool => $id > 0)));
		if ($bookIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::BOOK_FILES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('book_id', $qb->createNamedParameter($bookIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('is_primary', 'DESC')
			->addOrderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[(int)$row['book_id']][] = [
				'fileId' => (int)$row['file_id'],
				'format' => (string)$row['format'],
				'role' => (string)$row['role'],
				'isPrimary' => (int)$row['is_primary'] === 1,
				'fingerprint' => $row['fingerprint'] !== null ? (string)$row['fingerprint'] : null,
				'addedAt' => (int)$row['added_at'],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/** @return array<string,mixed>|null */
	private function findRow(string $userId, int $bookId, int $fileId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::BOOK_FILES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}
}
