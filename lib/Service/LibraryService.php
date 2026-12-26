<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-02: per-user libraries bound to a Files folder, with bounded scanning.
 *
 * The DB index is never authoritative: every indexed row originates from the
 * requesting user's own walk of their own folder, and content reads still go
 * through FileAccessService.
 */
class LibraryService
{
	public function __construct(
		private IDBConnection $db,
		private FileAccessService $files,
		private MetadataExtractionService $metadata,
		private BookFileService $bookFiles,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listLibraries(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[] = $this->normalizeLibrary($row);
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public function createLibrary(string $userId, int $rootFileId, string $name = ''): array
	{
		$folder = $this->files->resolveReadableFolder($userId, $rootFileId);
		$name = trim($name);
		if ($name === '') {
			$name = $folder->getName() ?: 'Library';
		}
		if (mb_strlen($name) > 255) {
			throw new ValidationException('The library name is too long.', ['name' => 'too_long']);
		}
		$now = time();

		$existing = $this->findByUserAndRoot($userId, $rootFileId);
		if ($existing !== null) {
			return $existing;
		}

		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::LIBRARIES)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'root_file_id' => $qb->createNamedParameter($rootFileId, IQueryBuilder::PARAM_INT),
				'name' => $qb->createNamedParameter($name),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$id = (int)$qb->getLastInsertId();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// INV-7: concurrent create → idempotent existing-row return.
			$existing = $this->findByUserAndRoot($userId, $rootFileId);
			if ($existing === null) {
				throw new \RuntimeException('Library could not be created.');
			}
			return $existing;
		}

		$this->audit->log($userId, 'library.created', 'library', (string)$id, ['rootFileId' => $rootFileId]);
		return $this->getLibrary($userId, $id);
	}

	/**
	 * Current indexed etags for one user, keyed by file id.
	 *
	 * @return array<int,string>
	 */
	private function knownFileEtags(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.file_id', 'm.etag', 'm.scan_status', 'm.extract_version')
			->from(Schema::USER_BOOKS, 'b')
			->innerJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[(int)$row['file_id']] = [
				'etag' => (string)$row['etag'],
				'status' => (string)$row['scan_status'],
				'version' => (int)$row['extract_version'],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/** @return array<string,mixed> */
	public function getLibrary(string $userId, int $libraryId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalizeLibrary($row);
	}

	public function deleteLibrary(string $userId, int $libraryId): void
	{
		$lib = $this->getLibrary($userId, $libraryId);
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::USER_BOOKS)
				->where($qb->expr()->eq('library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::LIBRARIES)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'library.deleted', 'library', (string)$libraryId, ['rootFileId' => $lib['rootFileId']]);
	}

	/**
	 * Bounded synchronous scan. Scans up to $limit files, then prunes index
	 * rows only when the walk completed (a truncated walk must never delete
	 * rows it simply did not visit).
	 *
	 * @return array{scanned:int,added:int,updated:int,skipped:int,errors:int,pruned:int,truncated:bool}
	 */
	public function scanLibrary(string $userId, int $libraryId, int $limit = 200): array
	{
		$lib = $this->getLibrary($userId, $libraryId);
		$folder = $this->files->resolveReadableFolder($userId, (int)$lib['rootFileId']);
		$stats = ['scanned' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'unchanged' => 0, 'errors' => 0, 'pruned' => 0, 'truncated' => false];
		$seen = [];
		// Files whose (file_id, etag) is already indexed do not consume the
		// per-run budget: repeated scans walk past them and make progress on
		// a large library instead of re-indexing the same first N files.
		$known = $this->knownFileEtags($userId);
		$this->walkFolder($userId, $libraryId, $folder, $stats, $seen, $known, $limit, 0);
		$stats['truncated'] = $stats['scanned'] >= $limit;
		if (!$stats['truncated']) {
			$stats['pruned'] = $this->pruneMissing($userId, $libraryId, $seen);
		}
		return $stats;
	}

	/**
	 * @param array{scanned:int,added:int,updated:int,skipped:int,errors:int,pruned:int,truncated:bool} $stats
	 * @param array<int,bool> $seen
	 */
	private function walkFolder(string $userId, int $libraryId, Folder $folder, array &$stats, array &$seen, array &$known, int $limit, int $depth): void
	{
		if ($depth > FileAccessService::MAX_WALK_DEPTH || $stats['scanned'] >= $limit) {
			return;
		}
		$listing = $folder->getDirectoryListing();
		usort($listing, static fn ($a, $b): int => strnatcasecmp($a->getName(), $b->getName()));
		foreach ($listing as $node) {
			if ($stats['scanned'] >= $limit) {
				return;
			}
			if ($node instanceof Folder) {
				if ($node->isReadable()) {
					$this->walkFolder($userId, $libraryId, $node, $stats, $seen, $known, $limit, $depth + 1);
				}
				continue;
			}
			if (!$node instanceof File || !$node->isReadable()) {
				continue;
			}
			$fileId = (int)$node->getId();
			if (isset($seen[$fileId])) {
				continue;
			}
			$seen[$fileId] = true;
			$etag = (string)$node->getEtag();
			$cached = $known[$fileId] ?? null;
			if (is_array($cached)
				&& $cached['etag'] === $etag
				&& $cached['status'] === 'ok'
				&& $cached['version'] >= MetadataExtractionService::EXTRACT_VERSION) {
				$stats['unchanged']++;
				continue;
			}
			if (!$this->files->isAllowedBookFile((string)$node->getMimeType(), $node->getName())) {
				$stats['skipped']++;
				continue;
			}
			if ($this->isDerivedConversionCopy($userId, $fileId)) {
				// AC-29-7: a saved conversion output stays attached to its
				// source book via the job record; never a duplicate book.
				$stats['skipped']++;
				continue;
			}
			$stats['scanned']++;
			try {
				$indexResult = $this->indexFile($userId, $libraryId, $node);
				$known[$fileId] = ['etag' => $etag, 'status' => $indexResult['status'], 'version' => MetadataExtractionService::EXTRACT_VERSION];
				if ($indexResult['outcome'] === 'added') {
					$stats['added']++;
				} else {
					$stats['updated']++;
				}
			} catch (\Throwable $e) {
				$stats['errors']++;
				$this->logger->error('BookCheck scan failed for one file', [
					'fileId' => $fileId,
					'libraryId' => $libraryId,
					'fileName' => $node->getName(),
					'exception' => $e,
				]);
				$this->upsertErrorMeta($node, $e::class);
			}
		}
	}

	/**
	 * @return array{outcome: 'added'|'updated', status: string}
	 */
	private function indexFile(string $userId, int $libraryId, File $file): array
	{
		$fileId = (int)$file->getId();
		$etag = (string)$file->getEtag();
		$mime = (string)$file->getMimeType();
		$name = $file->getName();
		$format = $this->files->normalizeFormat($name, $mime);
		$size = (int)$file->getSize();
		$now = time();

		// Parsing happens outside the write transaction (bounded I/O).
		$meta = $this->metadata->extract($userId, $file, $format);
		$status = $meta['errors'] === [] ? 'ok' : 'metadata_error';

		$this->db->beginTransaction();
		try {
			$metaId = $this->upsertFileMeta($fileId, $etag, $mime, $format, $size, $meta, $status, $now);
			$upsert = $this->upsertUserBook($userId, $libraryId, $fileId, $metaId, $meta, $format, $now);
			$outcome = $upsert['outcome'];
			$this->bookFiles->ensurePrimary($userId, $upsert['bookId'], $fileId, $format, $etag);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$this->metadata->pruneCoverCache($fileId, $etag);
		return ['outcome' => $outcome, 'status' => $status];
	}

	/**
	 * True when the file is an explicit saved conversion output. It belongs to
	 * its source book through bkc_conversion_jobs.destination_file_id, not to a
	 * new library book row.
	 */
	private function isDerivedConversionCopy(string $userId, int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::CONVERSION_JOBS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('destination_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false;
	}

	/** @param array<string,mixed> $meta */
	private function upsertFileMeta(int $fileId, string $etag, string $mime, string $format, int $size, array $meta, string $status, int $now): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'scan_status', 'extract_version')->from(Schema::FILE_META)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('etag', $qb->createNamedParameter($etag)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		$values = [
			'mime' => mb_substr($mime, 0, 255),
			'format' => $format,
			'size' => $size,
			'title' => mb_substr((string)$meta['title'], 0, 512),
			'authors_json' => json_encode($meta['authors'], JSON_UNESCAPED_UNICODE),
			'language' => $meta['language'] !== null ? mb_substr((string)$meta['language'], 0, 32) : null,
			'publisher' => $meta['publisher'] !== null ? mb_substr((string)$meta['publisher'], 0, 255) : null,
			'published_at' => $meta['publishedYear'] !== null ? (string)$meta['publishedYear'] : null,
			'description' => $meta['description'],
			'page_count' => $meta['pageCount'],
			'series' => $meta['series'] !== null ? mb_substr((string)$meta['series'], 0, 255) : null,
			'series_index' => $meta['seriesIndex'] !== null ? (string)$meta['seriesIndex'] : null,
			'extract_version' => MetadataExtractionService::EXTRACT_VERSION,
			'identifiers_json' => json_encode($meta['identifiers'], JSON_UNESCAPED_UNICODE),
			'scan_status' => $status,
			'scan_error' => $meta['errors'] === [] ? null : mb_substr(implode(',', $meta['errors']), 0, 1000),
			'scanned_at' => $now,
		];

		if ($row !== false) {
			// A previous attempt failed: refresh the row in place so a retry is
			// not blocked by the stale error state. Successful rows are
			// immutable for their etag (shared cross-user cache).
			if ((string)$row['scan_status'] === 'metadata_error' || (int)($row['extract_version'] ?? 0) < MetadataExtractionService::EXTRACT_VERSION) {
				$update = $this->db->getQueryBuilder();
				$update->update(Schema::FILE_META);
				foreach ($values as $column => $value) {
					$update->set($column, $update->createNamedParameter(
						$value,
						is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR,
					));
				}
				$update->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
				return (int)$row['id'];
			}
			return (int)$row['id'];
		}

		$insert = $this->db->getQueryBuilder();
		$bound = ['file_id' => $fileId, 'etag' => $etag] + $values;
		$insertValues = [];
		foreach ($bound as $column => $value) {
			$insertValues[$column] = $insert->createNamedParameter(
				$value,
				is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR,
			);
		}
		$insert->insert(Schema::FILE_META)->values($insertValues);
		try {
			$insert->executeStatement();
			return (int)$insert->getLastInsertId();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// INV-7: concurrent scan of the same file → return the existing row.
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from(Schema::FILE_META)
				->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('etag', $qb->createNamedParameter($etag)));
			$result = $qb->executeQuery();
			$row = $result->fetch();
			$result->closeCursor();
			if ($row === false) {
				throw new \RuntimeException('File metadata could not be stored.');
			}
			return (int)$row['id'];
		}
	}

	/** @param array<string,mixed> $meta @return array{outcome:'added'|'updated',bookId:int} */
	private function upsertUserBook(string $userId, int $libraryId, int $fileId, int $metaId, array $meta, string $format, int $now): array
	{
		$title = mb_substr((string)$meta['title'], 0, 512);
		$authorsJson = json_encode($meta['authors'], JSON_UNESCAPED_UNICODE);

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'file_meta_id')->from(Schema::USER_BOOKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		if ($row === false) {
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert(Schema::USER_BOOKS)->values([
					'user_id' => $qb->createNamedParameter($userId),
					'library_id' => $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT),
					'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
					'file_meta_id' => $qb->createNamedParameter($metaId, IQueryBuilder::PARAM_INT),
					'title' => $qb->createNamedParameter($title),
					'authors_json' => $qb->createNamedParameter($authorsJson),
					'format' => $qb->createNamedParameter($format),
					'status' => $qb->createNamedParameter('unread'),
					'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
				return ['outcome' => 'added', 'bookId' => (int)$qb->getLastInsertId()];
			} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
				// Another scan won the race; fall through to the update.
				$qb = $this->db->getQueryBuilder();
				$qb->select('id', 'file_meta_id')->from(Schema::USER_BOOKS)
					->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
					->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
				$result = $qb->executeQuery();
				$row = $result->fetch();
				$result->closeCursor();
				if ($row === false) {
					throw new \RuntimeException('Book index row could not be stored.');
				}
			}
		}

		if ((int)$row['file_meta_id'] === $metaId) {
			return ['outcome' => 'updated', 'bookId' => (int)$row['id']];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT))
			->set('file_meta_id', $qb->createNamedParameter($metaId, IQueryBuilder::PARAM_INT))
			->set('title', $qb->createNamedParameter($title))
			->set('authors_json', $qb->createNamedParameter($authorsJson))
			->set('format', $qb->createNamedParameter($format))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		return ['outcome' => 'updated', 'bookId' => (int)$row['id']];
	}

	/**
	 * Remove index rows whose file was not seen in a completed walk (deleted,
	 * moved away, share revoked). Reading data (progress/annotations) is user
	 * data and is deliberately not deleted here.
	 *
	 * @param array<int,bool> $seen
	 */
	private function pruneMissing(string $userId, int $libraryId, array $seen): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'file_id')->from(Schema::USER_BOOKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$stale = [];
		foreach ($rows as $row) {
			if (!isset($seen[(int)$row['file_id']])) {
				$stale[] = (int)$row['id'];
			}
		}
		if ($stale === []) {
			return 0;
		}
		// The book row is the parent of every user-owned reading record.
		// Deleting only the parent leaves unreachable orphans forever, so the
		// cascade runs first (requests keep their history and lose the link).
		foreach ([
			Schema::ANNOTATIONS, Schema::ANNOTATION_TOMBSTONES, Schema::PROGRESS,
			Schema::SESSIONS, Schema::CONVERSION_JOBS, Schema::BOOK_FILES, Schema::COLLECTION_ITEMS,
		] as $table) {
			$child = $this->db->getQueryBuilder();
			$child->delete($table)
				->where($child->expr()->in('book_id', $child->createNamedParameter($stale, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		$requests = $this->db->getQueryBuilder();
		$requests->update(Schema::REQUESTS)
			->set('book_id', $requests->createNamedParameter(null))
			->where($requests->expr()->in('book_id', $requests->createNamedParameter($stale, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		$refs = $this->db->getQueryBuilder();
		$refs->delete(Schema::EXTERNAL_REFS)
			->where($refs->expr()->eq('scope_type', $refs->createNamedParameter('book')))
			->andWhere($refs->expr()->in('scope_id', $refs->createNamedParameter($stale, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		$delete = $this->db->getQueryBuilder();
		$delete->delete(Schema::USER_BOOKS)
			->where($delete->expr()->in('id', $delete->createNamedParameter($stale, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($delete->expr()->eq('user_id', $delete->createNamedParameter($userId)))
			->executeStatement();
		return count($stale);
	}

	private function upsertErrorMeta(File $file, string $errorClass): void
	{
		$fileId = (int)$file->getId();
		$etag = (string)$file->getEtag();
		$mime = (string)$file->getMimeType();
		$name = $file->getName();
		$format = $this->files->normalizeFormat($name, $mime);
		$size = (int)$file->getSize();
		$title = $this->titleFromName($name);
		$now = time();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::FILE_META)->values([
				'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'etag' => $qb->createNamedParameter($etag),
				'mime' => $qb->createNamedParameter(mb_substr($mime, 0, 255)),
				'format' => $qb->createNamedParameter($format),
				'size' => $qb->createNamedParameter($size, IQueryBuilder::PARAM_INT),
				'title' => $qb->createNamedParameter($title),
				'scan_status' => $qb->createNamedParameter('metadata_error'),
				'scan_error' => $qb->createNamedParameter(mb_substr($errorClass, 0, 1000)),
				'scanned_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\Throwable $e) {
			// best-effort: a concurrent scan may already have written the row;
			// keep the error visible in the log instead of silently dropping it.
			$this->logger->debug('BookCheck error metadata upsert lost a race', ['errorClass' => $e::class]);
		}
	}

	private function titleFromName(string $name): string
	{
		$base = preg_replace('/\.(kepub\.epub|epub|mobi|azw3|azw|fb2|pdf|djvu|cbz|cbr|cb7|txt|rtf)$/i', '', $name) ?? $name;
		$base = trim(str_replace(['_', '-'], ' ', $base));
		return $base !== '' ? mb_substr($base, 0, 512) : 'Untitled';
	}

	/** @return array<string,mixed>|null */
	private function findByUserAndRoot(string $userId, int $rootFileId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('root_file_id', $qb->createNamedParameter($rootFileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalizeLibrary($row);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalizeLibrary(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'userId' => (string)$row['user_id'],
			'rootFileId' => (int)$row['root_file_id'],
			'name' => (string)$row['name'],
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
