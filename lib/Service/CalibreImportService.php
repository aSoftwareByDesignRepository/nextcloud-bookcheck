<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\CalibreDbSnapshot;
use OCA\BookCheck\Util\CalibreLibraryScanner;
use OCA\BookCheck\Util\CalibreOpfParser;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-03 / AC-03-6/8/9/10 / NFR-35 / NN-16: read-only, copy-only Calibre
 * migration.
 *
 * The Calibre folder is only ever read (metadata.db through a bounded
 * read-only snapshot, OPF sidecars, format files). Files are copied to the
 * target library; the source is never written, renamed, moved or deleted.
 * The import is chunked and resumable; each run stores config, cursor, counts
 * and reasons in bkc_import_runs, and a source checksum before/after proves
 * the Calibre library stayed byte-identical.
 */
class CalibreImportService
{
	public const MAX_BOOKS = CalibreDbSnapshot::MAX_BOOKS;
	public const CHUNK = 25;
	public const MAX_DEPTH = CalibreLibraryScanner::MAX_DEPTH;
	public const MAX_CHECKSUM_BYTES = 512 * 1024 * 1024;
	public const MAX_CHECKSUM_FILES = 20000;

	public const STATUS_PREVIEW = 'preview';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_FAILED = 'failed';

	/** Target fields an explicit column mapping may write. */
	public const MAPPABLE_FIELDS = ['title', 'series', 'publisher', 'language', 'description'];

	public function __construct(
		private IDBConnection $db,
		private FileAccessService $files,
		private CalibreDbSnapshot $snapshot,
		private CalibreOpfParser $opf,
		private LibraryService $libraries,
		private BookService $books,
		private MergeService $merge,
		private CoverOverrideService $coverOverrides,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Dry run: full inventory + report, zero writes anywhere.
	 *
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	public function preview(string $userId, int $sourceFolderId, array $options = []): array
	{
		$libraryId = $this->intOption($options, 'libraryId', 0);
		if ($libraryId > 0) {
			$this->libraries->getLibrary($userId, $libraryId);
		}
		$before = $this->folderChecksum($userId, $sourceFolderId);
		$inventory = $this->inventory($userId, $sourceFolderId, $options);
		$after = $this->folderChecksum($userId, $sourceFolderId);
		return $this->report($inventory, [
			'status' => self::STATUS_PREVIEW,
			'runId' => null,
			'checksumBefore' => $before,
			'checksumAfter' => $after,
			'checksumStable' => $before['digest'] === $after['digest'],
			'libraryId' => $libraryId > 0 ? $libraryId : null,
		]);
	}

	/**
	 * Persist a run and return it. Nothing is copied until applyChunk().
	 *
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	public function start(string $userId, int $sourceFolderId, int $libraryId, array $options = []): array
	{
		$library = $this->libraries->getLibrary($userId, $libraryId);
		try {
			// AC-03-8: a target the user cannot write is a named field error
			// before any run/book/copy exists.
			$this->files->resolveWritableFolder($userId, (int)$library['rootFileId']);
		} catch (NotFoundException) {
			throw new ValidationException('You cannot write to this library folder.', ['libraryId' => 'not_writable']);
		}
		$inventory = $this->inventory($userId, $sourceFolderId, $options);
		$config = [
			'sourceFolderId' => $sourceFolderId,
			'libraryId' => $libraryId,
			'columnMapping' => $this->columnMapping($options),
			'maxBooks' => max(1, min(self::MAX_BOOKS, (int)($options['maxBooks'] ?? self::MAX_BOOKS))),
			'checksumBefore' => $this->folderChecksum($userId, $sourceFolderId),
		];
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::IMPORT_RUNS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'kind' => $qb->createNamedParameter('calibre'),
			'status' => $qb->createNamedParameter(self::STATUS_RUNNING),
			'counts_json' => $qb->createNamedParameter((string)json_encode($inventory['counts'])),
			'reasons_json' => $qb->createNamedParameter((string)json_encode($inventory['reasons'])),
			'config_json' => $qb->createNamedParameter((string)json_encode($config)),
			'cursor' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$runId = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'calibre.import_started', 'import_run', (string)$runId, ['libraryId' => $libraryId, 'sourceFolderId' => $sourceFolderId]);
		return $this->getRun($userId, $runId);
	}

	/**
	 * Process the next chunk of a run.
	 *
	 * @return array<string,mixed> run row with `hasMore`
	 */
	public function applyChunk(string $userId, int $runId): array
	{
		$run = $this->loadRun($userId, $runId);
		if ($run['status'] !== self::STATUS_RUNNING) {
			throw new ValidationException('This import is not running.', ['run' => 'not_running']);
		}
		$config = $run['config'];
		$inventory = $this->inventory($userId, (int)$config['sourceFolderId'], $config);
		$books = $inventory['books'];
		usort($books, static fn(array $a, array $b): int => [$a['calibreId'] ?? PHP_INT_MAX, $a['relativePath']] <=> [$b['calibreId'] ?? PHP_INT_MAX, $b['relativePath']]);
		$cursor = (int)$run['cursor'];
		$chunk = [];
		foreach ($books as $book) {
			$key = (int)($book['calibreId'] ?? 0);
			if ($key <= $cursor) {
				continue;
			}
			$chunk[] = $book;
			if (count($chunk) >= self::CHUNK) {
				break;
			}
		}
		$counts = $run['counts'];
		$reasons = $run['reasons'];
		$library = $this->libraries->getLibrary($userId, (int)$config['libraryId']);
		$destination = $this->files->resolveWritableFolder($userId, (int)$library['rootFileId']);
		$mapping = (array)$config['columnMapping'];

		// Phase 1: copy formats for every ready book in the chunk. Merging is
		// deferred until after the last scan of the chunk: a scan after a merge
		// would re-index the merged-away format as a new book.
		$pending = [];
		foreach ($chunk as $book) {
			$cursor = max($cursor, (int)($book['calibreId'] ?? 0));
			if (($book['status'] ?? '') !== 'ready') {
				$reason = (string)($book['reason'] ?? 'skipped');
				$reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
				$counts['skipped'] = ($counts['skipped'] ?? 0) + 1;
				continue;
			}
			try {
				$prepared = $this->copyOne($userId, $book, $destination);
				if ($prepared === null) {
					$counts['skipped'] = ($counts['skipped'] ?? 0) + 1;
					$reasons['already_imported'] = ($reasons['already_imported'] ?? 0) + 1;
					continue;
				}
				$pending[] = $prepared;
			} catch (\Throwable $e) {
				$counts['errors'] = ($counts['errors'] ?? 0) + 1;
				$reasons['import_failed'] = ($reasons['import_failed'] ?? 0) + 1;
				$this->logger->warning('BookCheck Calibre import failed for one book', ['calibreId' => $book['calibreId'] ?? null, 'errorClass' => $e::class]);
			}
		}
		if ($pending !== []) {
			$this->libraries->scanLibrary($userId, (int)$config['libraryId'], 100);
			$allFiles = [];
			foreach ($pending as $prepared) {
				$allFiles = array_merge($allFiles, $prepared['fileIds']);
			}
			if (count($this->bookIdsForFiles($userId, $allFiles)) < count($allFiles)) {
				// Metadata extraction failed for a file: retry once so it still
				// becomes a book (filename fallback) instead of an orphan copy.
				$this->libraries->scanLibrary($userId, (int)$config['libraryId'], 100);
			}
			foreach ($pending as $prepared) {
				try {
					$outcome = $this->finishOne($userId, $prepared, $mapping);
					$counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
				} catch (\Throwable $e) {
					$counts['errors'] = ($counts['errors'] ?? 0) + 1;
					$reasons['import_failed'] = ($reasons['import_failed'] ?? 0) + 1;
					$this->logger->warning('BookCheck Calibre import post-process failed', ['calibreId' => $prepared['book']['calibreId'] ?? null, 'errorClass' => $e::class]);
				}
			}
		}

		$hasMore = count($chunk) >= self::CHUNK;
		$status = $hasMore ? self::STATUS_RUNNING : self::STATUS_DONE;
		$update = ['counts_json' => json_encode($counts), 'reasons_json' => json_encode($reasons), 'cursor' => $cursor, 'status' => $status];
		if (!$hasMore) {
			$checksumAfter = $this->folderChecksum($userId, (int)$config['sourceFolderId']);
			$update['finished_at'] = time();
			$config['checksumAfter'] = $checksumAfter;
			$config['checksumStable'] = ($config['checksumBefore']['digest'] ?? null) === $checksumAfter['digest'];
			$update['config_json'] = json_encode($config);
			$this->audit->log($userId, 'calibre.import_finished', 'import_run', (string)$runId, ['checksumStable' => $config['checksumStable']]);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::IMPORT_RUNS);
		foreach ($update as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value, $column === 'cursor' || $column === 'finished_at' ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		return $this->getRun($userId, $runId) + ['hasMore' => $hasMore];
	}

	public function cancel(string $userId, int $runId): array
	{
		$run = $this->loadRun($userId, $runId);
		if (in_array($run['status'], [self::STATUS_DONE, self::STATUS_CANCELLED], true)) {
			return $this->getRun($userId, $runId);
		}
		$config = $run['config'];
		$checksumAfter = $this->folderChecksum($userId, (int)$config['sourceFolderId']);
		$config['checksumAfter'] = $checksumAfter;
		$config['checksumStable'] = ($config['checksumBefore']['digest'] ?? null) === $checksumAfter['digest'];
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::IMPORT_RUNS)
			->set('status', $qb->createNamedParameter(self::STATUS_CANCELLED))
			->set('config_json', $qb->createNamedParameter((string)json_encode($config)))
			->set('finished_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'calibre.import_cancelled', 'import_run', (string)$runId, ['checksumStable' => $config['checksumStable']]);
		return $this->getRun($userId, $runId);
	}

	/** @return array<string,mixed> */
	public function getRun(string $userId, int $runId): array
	{
		$run = $this->loadRun($userId, $runId);
		$config = $run['config'];
		return [
			'id' => $run['id'],
			'kind' => 'calibre',
			'status' => $run['status'],
			'cursor' => $run['cursor'],
			'counts' => $run['counts'],
			'reasons' => $run['reasons'],
			'config' => [
				'sourceFolderId' => $config['sourceFolderId'] ?? null,
				'libraryId' => $config['libraryId'] ?? null,
				'columnMapping' => $config['columnMapping'] ?? [],
				'checksumBefore' => $config['checksumBefore'] ?? null,
				'checksumAfter' => $config['checksumAfter'] ?? null,
				'checksumStable' => $config['checksumStable'] ?? null,
			],
			'createdAt' => $run['createdAt'],
			'finishedAt' => $run['finishedAt'],
		];
	}

	/**
	 * Byte checksum over every readable file in the source folder, streamed
	 * through FileAccessService. Identical digest before/after proves the
	 * Calibre library was not modified.
	 *
	 * @return array{digest:string,files:int,bytes:int,complete:bool}
	 */
	public function folderChecksum(string $userId, int $sourceFolderId): array
	{
		$root = $this->files->resolveReadableFolder($userId, $sourceFolderId);
		$hashes = [];
		$bytes = 0;
		$complete = true;
		$this->checksumWalk($root, '', $hashes, $bytes, $complete);
		ksort($hashes);
		return [
			'digest' => hash('sha256', (string)json_encode($hashes)),
			'files' => count($hashes),
			'bytes' => $bytes,
			'complete' => $complete,
		];
	}

	/** @param array<string,string> $hashes */
	private function checksumWalk(Folder $folder, string $prefix, array &$hashes, int &$bytes, bool &$complete): void
	{
		foreach ($folder->getDirectoryListing() as $node) {
			if (count($hashes) >= self::MAX_CHECKSUM_FILES || $bytes > self::MAX_CHECKSUM_BYTES) {
				$complete = false;
				return;
			}
			$path = $prefix . $node->getName();
			if ($node instanceof Folder) {
				$this->checksumWalk($node, $path . '/', $hashes, $bytes, $complete);
				continue;
			}
			if (!$node instanceof File || !$node->isReadable()) {
				continue;
			}
			$bytes += (int)$node->getSize();
			$context = hash_init('sha256');
			$stream = $this->files->openReadStream($node);
			try {
				hash_update_stream($context, $stream);
			} finally {
				fclose($stream);
			}
			$hashes[$path] = hash_final($context);
		}
	}

	/**
	 * Read-only inventory of the Calibre folder: metadata.db snapshot when
	 * possible, otherwise metadata.opf sidecars; format files per book.
	 *
	 * @param array<string,mixed> $options
	 * @return array{books:list<array<string,mixed>>,counts:array<string,int>,reasons:array<string,int>,customColumns:array<string,mixed>,sqlite:array<string,mixed>}
	 */
	private function inventory(string $userId, int $sourceFolderId, array $options): array
	{
		$root = $this->files->resolveReadableFolder($userId, $sourceFolderId);
		$folders = [];
		$this->walkFolders($root, '', 0, $folders);
		$metaDb = null;
		foreach ($root->getDirectoryListing() as $node) {
			if ($node instanceof File && $node->getName() === 'metadata.db') {
				$metaDb = $node;
				break;
			}
		}
		$dbBooks = [];
		$custom = ['columns' => [], 'values' => []];
		$sqlite = ['available' => $this->snapshot->sqliteAvailable(), 'used' => false, 'reason' => null];
		if ($metaDb !== null) {
			try {
				$dbBooks = $this->files->withLocalCopy($metaDb, function (string $path) use (&$custom, &$sqlite): array {
					$db = $this->snapshot->open($path);
					if ($db === null) {
						return [];
					}
					$sqlite['used'] = true;
					try {
						$books = $this->snapshot->readBooks($db);
						$custom = $this->snapshot->readCustomColumns($db);
						return $books;
					} finally {
						$this->snapshot->close($db);
					}
				}, CalibreDbSnapshot::MAX_DB_BYTES);
			} catch (\Throwable $e) {
				$sqlite['reason'] = 'snapshot_failed';
			}
			if ($dbBooks === []) {
				$sqlite['reason'] = $sqlite['reason'] ?? $this->snapshot->lastReason() ?? 'db_empty';
			}
		} else {
			$sqlite['reason'] = 'no_metadata_db';
		}

		$books = [];
		$counts = ['total' => 0, 'ready' => 0, 'skipped' => 0];
		$reasons = [];
		$mapping = $this->columnMapping($options);
		$customColumns = ['seen' => [], 'mapped' => [], 'skipped' => []];
		foreach ($custom['columns'] as $column) {
			$label = (string)$column['label'];
			$customColumns['seen'][] = $label;
			if (isset($mapping[$label]) && in_array($column['datatype'], ['text', 'series'], true)) {
				$customColumns['mapped'][$label] = $mapping[$label];
			} else {
				$customColumns['skipped'][] = $label;
			}
		}

		if ($dbBooks !== []) {
			$byPath = [];
			foreach ($dbBooks as $row) {
				$byPath[(string)$row['relativePath']] = $row;
			}
			foreach ($folders as $relative => $folderInfo) {
				$row = $byPath[$relative] ?? null;
				if ($row === null) {
					$counts['total']++;
					$counts['skipped']++;
					$reasons['not_in_db'] = ($reasons['not_in_db'] ?? 0) + 1;
					continue;
				}
				$customValues = $custom['values'][$row['calibreId']] ?? [];
				$book = $this->bookFromDbRow($row, $folderInfo, $customValues, $mapping);
				$books[] = $book;
			}
			foreach ($dbBooks as $row) {
				if (!isset($folders[(string)$row['relativePath']])) {
					$books[] = ['calibreId' => $row['calibreId'], 'uuid' => $row['uuid'], 'relativePath' => (string)$row['relativePath'], 'title' => (string)$row['title'], 'status' => 'skip', 'reason' => 'folder_missing', 'formats' => []];
				}
			}
		} else {
			// OPF fallback, with an explicit note in the report.
			foreach ($folders as $relative => $folderInfo) {
				if ($folderInfo['opf'] === null) {
					continue;
				}
				$book = $this->bookFromOpf($userId, $relative, $folderInfo);
				$books[] = $book;
			}
		}

		foreach ($books as $book) {
			$counts['total']++;
			if (($book['status'] ?? '') === 'ready') {
				$counts['ready']++;
			} else {
				$counts['skipped']++;
				$reason = (string)($book['reason'] ?? 'skipped');
				$reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
			}
		}
		usort($books, static fn(array $a, array $b): int => [$a['calibreId'] ?? PHP_INT_MAX, $a['relativePath']] <=> [$b['calibreId'] ?? PHP_INT_MAX, $b['relativePath']]);
		return compact('books', 'counts', 'reasons', 'customColumns', 'sqlite');
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array{folder:Folder,formats:array<string,File>,opf:?File,cover:?File} $folderInfo
	 * @param array<string,mixed> $customValues
	 * @param array<string,string> $mapping
	 * @return array<string,mixed>
	 */
	private function bookFromDbRow(array $row, array $folderInfo, array $customValues, array $mapping): array
	{
		$formats = $folderInfo['formats'];
		$book = [
			'calibreId' => (int)$row['calibreId'],
			'uuid' => $row['uuid'] !== null ? (string)$row['uuid'] : null,
			'relativePath' => (string)$row['relativePath'],
			'title' => (string)$row['title'],
			'authors' => $row['authors'],
			'series' => $row['series'],
			'seriesIndex' => $row['seriesIndex'],
			'tags' => $row['tags'],
			'publisher' => $row['publisher'],
			'pubdate' => $row['pubdate'],
			'languages' => $row['languages'],
			'rating' => $row['rating'],
			'description' => $row['description'],
			'identifiers' => $row['identifiers'],
			'coverFileId' => $folderInfo['cover'] !== null ? (int)$folderInfo['cover']->getId() : null,
			'custom' => [],
			'formats' => array_keys($formats),
			'formatIds' => array_map(static fn(File $f): int => (int)$f->getId(), array_values($formats)),
			'status' => $formats === [] ? 'skip' : 'ready',
			'reason' => $formats === [] ? 'no_supported_format' : null,
		];
		foreach ($mapping as $label => $field) {
			if (isset($customValues[$label])) {
				$book['custom'][$field] = $customValues[$label];
			}
		}
		return $book;
	}

	/**
	 * @param array{folder:Folder,formats:array<string,File>,opf:?File,cover:?File} $folderInfo
	 * @return array<string,mixed>
	 */
	private function bookFromOpf(string $userId, string $relative, array $folderInfo): array
	{
		$base = ['calibreId' => null, 'uuid' => null, 'relativePath' => $relative, 'title' => $relative, 'authors' => [], 'series' => null, 'seriesIndex' => null, 'tags' => [], 'publisher' => null, 'pubdate' => null, 'languages' => [], 'rating' => null, 'description' => null, 'identifiers' => [], 'coverFileId' => $folderInfo['cover'] !== null ? (int)$folderInfo['cover']->getId() : null, 'custom' => [], 'formats' => array_keys($folderInfo['formats']), 'formatIds' => array_map(static fn(File $f): int => (int)$f->getId(), array_values($folderInfo['formats']))];
		if ($folderInfo['opf'] === null) {
			return $base + ['status' => 'skip', 'reason' => 'no_metadata_opf'];
		}
		try {
			$parsed = $this->files->withLocalCopy($folderInfo['opf'], fn(string $path): array => $this->opf->parse((string)file_get_contents($path, false, null, 0, CalibreOpfParser::MAX_OPF_BYTES)), CalibreOpfParser::MAX_OPF_BYTES);
		} catch (\Throwable) {
			return $base + ['status' => 'skip', 'reason' => 'opf_invalid'];
		}
		$book = array_merge($base, [
			'title' => (string)($parsed['title'] ?? $relative),
			'authors' => $parsed['authors'],
			'series' => $parsed['series'],
			'seriesIndex' => $parsed['seriesIndex'],
			'tags' => $parsed['tags'],
			'publisher' => $parsed['publisher'],
			'pubdate' => $parsed['publishedAt'],
			'languages' => $parsed['languages'],
			'rating' => $parsed['rating'],
			'description' => $parsed['description'],
			'identifiers' => $parsed['identifiers'],
			'uuid' => $parsed['uuid'],
			'skippedColumns' => $parsed['skippedColumns'],
		]);
		return $book + ['status' => $book['formatIds'] === [] ? 'skip' : 'ready', 'reason' => $book['formatIds'] === [] ? 'no_supported_format' : null];
	}

	/**
	 * @param array<string,array{folder:Folder,formats:array<string,File>,opf:?File,cover:?File}> $folders
	 */
	private function walkFolders(Folder $folder, string $prefix, int $depth, array &$folders): void
	{
		if ($depth > self::MAX_DEPTH || count($folders) >= self::MAX_BOOKS) {
			return;
		}
		$formats = [];
		$opf = null;
		$cover = null;
		$subfolders = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				$subfolders[] = $node;
				continue;
			}
			if (!$node instanceof File) {
				continue;
			}
			$name = strtolower($node->getName());
			$extension = pathinfo($name, PATHINFO_EXTENSION);
			if ($name === 'metadata.opf') {
				$opf = $node;
			} elseif (in_array($name, ['cover.jpg', 'cover.png'], true)) {
				$cover = $node;
			} elseif (in_array($extension, CalibreLibraryScanner::SUPPORTED_FORMATS, true)) {
				$formats[$node->getName()] = $node;
			}
		}
		if ($opf !== null || $formats !== []) {
			ksort($formats, SORT_NATURAL | SORT_FLAG_CASE);
			$folders[$prefix === '' ? '.' : rtrim($prefix, '/')] = ['folder' => $folder, 'formats' => $formats, 'opf' => $opf, 'cover' => $cover];
		}
		foreach ($subfolders as $subfolder) {
			$this->walkFolders($subfolder, $prefix . $subfolder->getName() . '/', $depth + 1, $folders);
		}
	}

	/**
	 * Copy one book's formats, index them, merge multi-format into one book and
	 * write the mapped overlay. Returns the outcome key.
	 *
	 * @param array<string,mixed> $book
	 * @param array<string,string> $mapping
	 */
	/**
	 * Copy one book's formats into the destination. Returns null when the book
	 * was already imported (uuid match); merging/indexing happens later.
	 *
	 * @param array<string,mixed> $book
	 * @return array{book:array<string,mixed>,fileIds:list<int>}|null
	 */
	private function copyOne(string $userId, array $book, Folder $destination): ?array
	{
		$uuid = $book['uuid'] !== null ? (string)$book['uuid'] : null;
		if ($uuid !== null && $this->findByUuid($userId, 0, $uuid) !== null) {
			return null;
		}
		$formatIds = is_array($book['formatIds'] ?? null) ? $book['formatIds'] : [];
		if ($formatIds === []) {
			return null;
		}
		$fileIds = [];
		foreach ($formatIds as $fileId) {
			$source = $this->files->resolveReadableFile($userId, (int)$fileId);
			$extension = pathinfo($source->getName(), PATHINFO_EXTENSION);
			$base = trim((string)$book['title'] . (($book['authors'] ?? []) !== [] ? ' - ' . $book['authors'][0] : ''));
			$name = $this->uniqueName($destination, $this->safeName($base !== '' ? $base : pathinfo($source->getName(), PATHINFO_FILENAME), $extension));
			$target = $destination->newFile($name);
			$stream = $this->files->openReadStream($source);
			try {
				$target->putContent($stream);
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			$fileIds[] = (int)$target->getId();
		}
		return ['book' => $book, 'fileIds' => $fileIds];
	}

	/**
	 * Merge the indexed copies into one book and write the overlay.
	 *
	 * @param array{book:array<string,mixed>,fileIds:list<int>} $prepared
	 * @param array<string,string> $mapping
	 */
	private function finishOne(string $userId, array $prepared, array $mapping): string
	{
		$book = $prepared['book'];
		$bookIds = $this->bookIdsForFiles($userId, $prepared['fileIds']);
		if ($bookIds === []) {
			throw new \RuntimeException('import_index_missing');
		}
		$keep = array_shift($bookIds);
		if ($bookIds !== []) {
			$this->merge->merge($userId, $keep, $bookIds);
		}
		$this->applyOverlay($userId, $keep, $book, $mapping);
		if (($book['coverFileId'] ?? null) !== null) {
			$this->applyCover($userId, $keep, (int)$book['coverFileId']);
		}
		if ($book['uuid'] !== null) {
			$this->rememberUuid($userId, $keep, (string)$book['uuid']);
		}
		$this->audit->log($userId, 'calibre.book_imported', 'book', (string)$keep, ['calibreId' => $book['calibreId'] ?? null]);
		return 'imported';
	}

	/**
	 * @param list<int> $fileIds
	 * @return list<int> distinct book ids in file order
	 */
	private function bookIdsForFiles(string $userId, array $fileIds): array
	{
		$ids = [];
		foreach ($fileIds as $fileId) {
			$created = $this->books->findByFileId($userId, $fileId);
			if ($created !== null && !in_array((int)$created['id'], $ids, true)) {
				$ids[] = (int)$created['id'];
			}
		}
		return $ids;
	}

	/** @return array<string,mixed>|null */
	private function findByUuid(string $userId, int $libraryId, string $uuid): ?array
	{
		$like = '%' . $this->db->escapeLikeParameter($uuid) . '%';
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.title', 'm.identifiers_json')
			->from(Schema::USER_BOOKS, 'b')
			->innerJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->like('m.identifiers_json', $qb->createNamedParameter($like)))
			->setMaxResults(10);
		if ($libraryId > 0) {
			$qb->andWhere($qb->expr()->eq('b.library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			$identifiers = json_decode((string)($row['identifiers_json'] ?? '[]'), true);
			foreach (is_array($identifiers) ? $identifiers : [] as $identifier) {
				$value = (string)($identifier['normalizedValue'] ?? $identifier['rawValue'] ?? '');
				if ($value === $uuid) {
					return ['id' => (int)$row['id'], 'title' => (string)$row['title']];
				}
			}
		}
		return null;
	}

	/** @param array<string,mixed> $book @param array<string,string> $mapping */
	private function applyOverlay(string $userId, int $bookId, array $book, array $mapping): void
	{
		$bookRow = $this->books->getBook($userId, $bookId);
		$fields = [];
		if (($book['title'] ?? '') !== '') {
			$fields['title'] = (string)$book['title'];
		}
		if (($book['authors'] ?? []) !== []) {
			$fields['authors'] = $book['authors'];
		}
		if (isset($mapping['title']) && ($book['custom']['title'] ?? null) !== null) {
			$fields['title'] = (string)$book['custom']['title'];
		}
		if ($fields !== []) {
			$this->books->updateBook($userId, $bookId, $fields);
		}
		$metaSet = [];
		if (($book['series'] ?? null) !== null) {
			$metaSet['series'] = (string)$book['series'];
		}
		if (($book['publisher'] ?? null) !== null) {
			$metaSet['publisher'] = (string)$book['publisher'];
		}
		if (($book['languages'] ?? []) !== []) {
			$metaSet['language'] = (string)$book['languages'][0];
		}
		if (($book['description'] ?? null) !== null) {
			$metaSet['description'] = (string)$book['description'];
		}
		foreach ($mapping as $label => $field) {
			if (isset($book['custom'][$field]) && in_array($field, ['series', 'publisher', 'language', 'description'], true)) {
				$metaSet[$field] = (string)$book['custom'][$field];
			}
		}
		if ($metaSet !== [] && $bookRow['fileMetaId'] !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::FILE_META);
			foreach ($metaSet as $column => $value) {
				$qb->set($column, $qb->createNamedParameter($value));
			}
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$bookRow['fileMetaId'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}

	private function applyCover(string $userId, int $bookId, int $coverFileId): void
	{
		try {
			$cover = $this->files->resolveReadableFile($userId, $coverFileId, false);
			$extension = strtolower(pathinfo($cover->getName(), PATHINFO_EXTENSION));
			$mime = $extension === 'png' ? 'image/png' : 'image/jpeg';
			$bytes = $this->files->withLocalCopy($cover, fn(string $path): string => (string)file_get_contents($path), CoverOverrideService::MAX_BYTES);
			if ($bytes !== '') {
				$this->coverOverrides->set($userId, $bookId, $bytes, $mime);
			}
		} catch (\Throwable $e) {
			$this->logger->debug('BookCheck Calibre cover skipped', ['errorClass' => $e::class]);
		}
	}

	private function rememberUuid(string $userId, int $bookId, string $uuid): void
	{
		$book = $this->books->getBook($userId, $bookId);
		$existing = $book['identifiers'];
		foreach ($existing as $identifier) {
			if (($identifier['type'] ?? '') === 'calibre' && ($identifier['value'] ?? '') === $uuid) {
				return;
			}
		}
		$existing[] = ['type' => 'calibre', 'rawValue' => $uuid, 'normalizedValue' => $uuid, 'provenance' => 'calibre-db', 'verified' => true, 'canonicalIsbn13' => null];
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::FILE_META)
			->set('identifiers_json', $qb->createNamedParameter((string)json_encode(array_values($existing), JSON_UNESCAPED_UNICODE)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$book['fileMetaId'], IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function uniqueName(Folder $folder, string $name): string
	{
		if (!$folder->nodeExists($name)) {
			return $name;
		}
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		$base = $extension !== '' ? substr($name, 0, -(strlen($extension) + 1)) : $name;
		for ($i = 2; $i < 100; $i++) {
			$candidate = $base . ' (' . $i . ')' . ($extension !== '' ? '.' . $extension : '');
			if (!$folder->nodeExists($candidate)) {
				return $candidate;
			}
		}
		throw new \RuntimeException('dock_name_exhausted');
	}

	private function safeName(string $base, string $extension): string
	{
		$base = preg_replace('/[\/\\\\\x00-\x1F\x7F]/u', ' ', $base) ?? $base;
		$base = trim(preg_replace('/\s+/u', ' ', $base) ?? $base);
		$base = mb_substr($base !== '' ? $base : 'book', 0, 150);
		return $extension !== '' ? $base . '.' . $extension : $base;
	}

	/**
	 * @param array{books:list<array<string,mixed>>,counts:array<string,int>,reasons:array<string,int>,customColumns:array<string,mixed>,sqlite:array<string,mixed>} $inventory
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	private function report(array $inventory, array $extra): array
	{
		$books = [];
		foreach (array_slice($inventory['books'], 0, 100) as $book) {
			$books[] = [
				'calibreId' => $book['calibreId'] ?? null,
				'uuid' => $book['uuid'] ?? null,
				'relativePath' => $book['relativePath'] ?? '',
				'title' => $book['title'] ?? '',
				'authors' => $book['authors'] ?? [],
				'series' => $book['series'] ?? null,
				'formats' => $book['formats'] ?? [],
				'status' => $book['status'] ?? 'skip',
				'reason' => $book['reason'] ?? null,
				'skippedColumns' => $book['skippedColumns'] ?? [],
			];
		}
		return array_merge([
			'counts' => $inventory['counts'],
			'reasons' => $inventory['reasons'],
			'customColumns' => $inventory['customColumns'],
			'sqlite' => $inventory['sqlite'],
			'books' => $books,
			'booksTruncated' => count($inventory['books']) > 100,
		], $extra);
	}

	/** @return array<string,mixed> */
	private function loadRun(string $userId, int $runId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::IMPORT_RUNS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter('calibre')));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$config = json_decode((string)($row['config_json'] ?? '{}'), true);
		return [
			'id' => (int)$row['id'],
			'status' => (string)$row['status'],
			'cursor' => (int)($row['cursor'] ?? 0),
			'counts' => json_decode((string)($row['counts_json'] ?? '{}'), true) ?: [],
			'reasons' => json_decode((string)($row['reasons_json'] ?? '{}'), true) ?: [],
			'config' => is_array($config) ? $config : [],
			'createdAt' => (int)$row['created_at'],
			'finishedAt' => $row['finished_at'] !== null ? (int)$row['finished_at'] : null,
		];
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array<string,string>
	 */
	private function columnMapping(array $options): array
	{
		$raw = $options['columnMapping'] ?? [];
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $label => $field) {
			if (is_string($label) && is_string($field) && in_array($field, self::MAPPABLE_FIELDS, true)) {
				$out[mb_substr($label, 0, 64)] = $field;
			}
		}
		return $out;
	}

	private function intOption(array $options, string $key, int $default): int
	{
		return is_numeric($options[$key] ?? null) ? (int)$options[$key] : $default;
	}
}
