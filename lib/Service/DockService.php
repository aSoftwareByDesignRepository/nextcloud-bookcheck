<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Notification\BookNotifier;
use OCA\BookCheck\Util\DockRules;
use OCA\BookCheck\Util\MatchScore;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * FM-03 Library Dock.
 *
 * A dock is a per-user inbox folder bound to one of the user's libraries.
 * Files dropped there are reviewed (metadata layers, match score, hold
 * reason) before they are filed into the library. Filing is a real Files
 * copy/move: the dock never invents bytes, never overwrites an existing
 * path, and every source file is re-resolved through FileAccessService.
 */
class DockService
{
	public const MAX_SCAN = 200;
	public const MAX_ITEMS = 100;
	private const ITEM_PAGE = 100;

	public function __construct(
		private IDBConnection $db,
		private FileAccessService $files,
		private MetadataExtractionService $metadata,
		private LibraryService $libraries,
		private BookService $books,
		private MatchScore $matchScore,
		private MergeService $merge,
		private UploadService $upload,
		private AuditService $audit,
		private INotificationManager $notifications,
		private AccessControlService $access,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listDocks(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalizeDock($row), $rows);
	}

	/**
	 * Upload a book into this dock's folder and evaluate it immediately.
	 * The dock folder is the write destination, never the library.
	 *
	 * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $upload
	 * @return array{file:array<string,mixed>,scan:array<string,mixed>}
	 */
	public function receiveUpload(string $userId, int $dockId, array $upload): array
	{
		$dock = $this->getDock($userId, $dockId);
		if (!$dock['enabled']) {
			throw new ValidationException('This dock is turned off.', ['dockId' => 'disabled']);
		}
		$file = $this->upload->upload($userId, (int)$dock['rootFileId'], $upload);
		$scan = $this->scanDock($userId, $dockId);
		$this->audit->log($userId, 'dock.uploaded', 'dock', (string)$dockId, ['fileId' => $file['fileId']]);
		return ['file' => $file, 'scan' => $scan];
	}

	/** @return array<string,mixed> */
	public function getDock(string $userId, int $dockId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCKS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalizeDock($row);
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	public function createDock(string $userId, int $rootFileId, int $libraryId, string $name = '', array $options = []): array
	{
		$folder = $this->files->resolveReadableFolder($userId, $rootFileId);
		$this->libraries->getLibrary($userId, $libraryId); // ownership
		$name = trim($name) !== '' ? mb_substr(trim($name), 0, 255) : ($folder->getName() ?: 'Dock');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::DOCKS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($name),
			'root_file_id' => $qb->createNamedParameter($rootFileId, IQueryBuilder::PARAM_INT),
			'library_id' => $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT),
			'destination_file_id' => $qb->createNamedParameter($this->intOrNull($options['destinationFileId'] ?? null), IQueryBuilder::PARAM_INT),
			'enabled' => $qb->createNamedParameter(($options['enabled'] ?? true) ? 1 : 0, IQueryBuilder::PARAM_INT),
			'auto_fetch' => $qb->createNamedParameter(($options['autoFetch'] ?? false) ? 1 : 0, IQueryBuilder::PARAM_INT),
			'auto_file' => $qb->createNamedParameter(($options['autoFile'] ?? false) ? 1 : 0, IQueryBuilder::PARAM_INT),
			'confidence_threshold' => $qb->createNamedParameter(DockRules::threshold($options['confidenceThreshold'] ?? null), IQueryBuilder::PARAM_INT),
			'metadata_mode' => $qb->createNamedParameter(DockRules::metadataMode((string)($options['metadataMode'] ?? ''))),
			'join_matching' => $qb->createNamedParameter(($options['joinMatching'] ?? false) ? 1 : 0, IQueryBuilder::PARAM_INT),
			'keep_original' => $qb->createNamedParameter(($options['keepOriginal'] ?? true) ? 1 : 0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException('This folder already has a dock.', ['rootFileId' => 'exists']);
		}
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'dock.created', 'dock', (string)$id, ['libraryId' => $libraryId]);
		return $this->getDock($userId, $id);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateDock(string $userId, int $dockId, array $fields): array
	{
		$dock = $this->getDock($userId, $dockId);
		$set = [];
		if (array_key_exists('name', $fields)) {
			$name = trim((string)$fields['name']);
			if ($name === '') {
				throw new ValidationException('Give the dock a name.', ['name' => 'required']);
			}
			$set['name'] = mb_substr($name, 0, 255);
		}
		if (array_key_exists('libraryId', $fields)) {
			$this->libraries->getLibrary($userId, (int)$fields['libraryId']);
			$set['library_id'] = (int)$fields['libraryId'];
		}
		if (array_key_exists('destinationFileId', $fields)) {
			$dest = $this->intOrNull($fields['destinationFileId']);
			if ($dest !== null) {
				$this->files->resolveWritableFolder($userId, $dest);
			}
			$set['destination_file_id'] = $dest;
		}
		foreach (['enabled' => 'enabled', 'autoFetch' => 'auto_fetch', 'autoFile' => 'auto_file', 'joinMatching' => 'join_matching', 'keepOriginal' => 'keep_original'] as $in => $col) {
			if (array_key_exists($in, $fields)) {
				$set[$col] = $fields[$in] ? 1 : 0;
			}
		}
		if (array_key_exists('confidenceThreshold', $fields)) {
			$set['confidence_threshold'] = DockRules::threshold($fields['confidenceThreshold']);
		}
		if (array_key_exists('metadataMode', $fields)) {
			$set['metadata_mode'] = DockRules::metadataMode((string)$fields['metadataMode']);
		}
		if ($set !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::DOCKS);
			foreach ($set as $column => $value) {
				$qb->set($column, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
		}
		$this->audit->log($userId, 'dock.updated', 'dock', (string)$dockId, ['fields' => array_keys($fields)]);
		return $this->getDock($userId, $dockId);
	}

	public function deleteDock(string $userId, int $dockId): void
	{
		$dock = $this->getDock($userId, $dockId);
		$this->db->beginTransaction();
		try {
			foreach ([Schema::DOCK_ITEMS] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('dock_id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
					->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::DOCKS)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'dock.deleted', 'dock', (string)$dockId, []);
	}

	/**
	 * Discover files in the dock folder and evaluate them.
	 *
	 * @return array{scanned:int,added:int,updated:int,skipped:int,filed:int,errors:int,folderRemoved:bool}
	 */
	public function scanDock(string $userId, int $dockId, int $limit = self::MAX_SCAN): array
	{
		$dock = $this->getDock($userId, $dockId);
		$limit = max(1, min(self::MAX_SCAN, $limit));
		$stats = ['scanned' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'filed' => 0, 'errors' => 0, 'folderRemoved' => false];
		try {
			$folder = $this->files->resolveReadableFolder($userId, (int)$dock['rootFileId']);
		} catch (NotFoundException) {
			$stats['folderRemoved'] = true;
			return $stats;
		}
		$known = $this->knownItems($userId, $dockId);
		$listing = $folder->getDirectoryListing();
		usort($listing, static fn($a, $b): int => strnatcasecmp($a->getName(), $b->getName()));
		foreach ($listing as $node) {
			if ($stats['scanned'] >= $limit) {
				break;
			}
			if (!$node instanceof File || !$node->isReadable()) {
				continue;
			}
			if (!$this->files->isAllowedBookFile((string)$node->getMimeType(), $node->getName())) {
				$stats['skipped']++;
				continue;
			}
			$stats['scanned']++;
			$fileId = (int)$node->getId();
			$etag = (string)$node->getEtag();
			if (isset($known[$fileId]) && $known[$fileId] === $etag) {
				continue;
			}
			try {
				$outcome = $this->evaluateFile($userId, $dock, $node);
				$stats[$outcome === 'added' ? 'added' : 'updated']++;
			} catch (\Throwable $e) {
				$stats['errors']++;
				$this->logger->warning('BookCheck dock scan failed for one file', ['fileId' => $fileId, 'errorClass' => $e::class]);
			}
		}
		if ($dock['autoFile'] && $dock['enabled']) {
			foreach ($this->listItems($userId, $dockId, 'ready', '', 50) as $item) {
				try {
					$result = $this->fileItem($userId, (int)$item['id']);
					if (($result['item']['status'] ?? '') === DockRules::STATUS_FILED) {
						$stats['filed']++;
					}
				} catch (\Throwable) {
					// per-item error state is already recorded
				}
			}
		}
		// One batched notification for items waiting on review, never per file.
		$waiting = count($this->listItems($userId, $dockId, DockRules::STATUS_READY, '', 100))
			+ count($this->listItems($userId, $dockId, DockRules::STATUS_HOLD, '', 100));
		if ($waiting > 0) {
			$this->notifyDockReady($userId, $waiting);
		}
		return $stats;
	}

	/** @return array<int,string> fileId => etag */
	private function knownItems(string $userId, int $dockId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('file_id', 'etag')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('dock_id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[(int)$row['file_id']] = (string)($row['etag'] ?? '');
		}
		$result->closeCursor();
		return $out;
	}

	/** @return 'added'|'updated' */
	private function evaluateFile(string $userId, array $dock, File $file): string
	{
		$format = $this->files->normalizeFormat($file->getName(), (string)$file->getMimeType());
		$meta = $this->metadata->extract($userId, $file, $format);
		$embedded = $this->bookMetadata($meta);
		if (!isset($embedded['title'])) {
			// A supported format without an embedded title is still usable: the
			// filename is the honest fallback, not a parser error.
			$embedded['title'] = pathinfo($file->getName(), PATHINFO_FILENAME);
		}
		// `unsupported_format` means "no embedded metadata for this format",
		// not a corrupt file: extraction fell back to the filename.
		$errors = is_array($meta['errors'] ?? null) ? array_values(array_diff($meta['errors'], ['unsupported_format'])) : [];
		$merged = DockRules::mergeMetadata($dock['metadataMode'], $embedded, [], [], []);
		[$matchBookId, $score] = $this->bestMatch($userId, (int)$dock['libraryId'], $merged);
		$already = $matchBookId !== null && $score >= 95;
		$hold = DockRules::holdReason([
			'parserError' => $errors !== [],
			'alreadyInLibrary' => $already && !$dock['joinMatching'],
			'score' => $score,
			'threshold' => $dock['confidenceThreshold'],
		]);
		$status = DockRules::statusFor($hold);
		$payload = json_encode([
			'embedded' => $embedded,
			'local' => [],
			'fetched' => [],
			'merged' => $merged,
			'reasons' => $errors,
		], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$now = time();
		$existing = $this->findItemByFile($userId, (int)$dock['id'], (int)$file->getId());
		$qb = $this->db->getQueryBuilder();
		if ($existing !== null) {
			$qb->update(Schema::DOCK_ITEMS)
				->set('etag', $qb->createNamedParameter(mb_substr((string)$file->getEtag(), 0, 64)))
				->set('name', $qb->createNamedParameter(mb_substr($file->getName(), 0, 255)))
				->set('format', $qb->createNamedParameter($format))
				->set('size', $qb->createNamedParameter((int)$file->getSize(), IQueryBuilder::PARAM_INT))
				->set('status', $qb->createNamedParameter($status))
				->set('hold_reason', $qb->createNamedParameter($hold))
				->set('match_score', $qb->createNamedParameter($score, IQueryBuilder::PARAM_INT))
				->set('match_book_id', $qb->createNamedParameter($matchBookId, IQueryBuilder::PARAM_INT))
				->set('metadata_json', $qb->createNamedParameter($payload))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return 'updated';
		}
		$qb->insert(Schema::DOCK_ITEMS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'dock_id' => $qb->createNamedParameter((int)$dock['id'], IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$file->getId(), IQueryBuilder::PARAM_INT),
			'etag' => $qb->createNamedParameter(mb_substr((string)$file->getEtag(), 0, 64)),
			'name' => $qb->createNamedParameter(mb_substr($file->getName(), 0, 255)),
			'format' => $qb->createNamedParameter($format),
			'size' => $qb->createNamedParameter((int)$file->getSize(), IQueryBuilder::PARAM_INT),
			'status' => $qb->createNamedParameter($status),
			'hold_reason' => $qb->createNamedParameter($hold),
			'match_score' => $qb->createNamedParameter($score, IQueryBuilder::PARAM_INT),
			'match_book_id' => $qb->createNamedParameter($matchBookId, IQueryBuilder::PARAM_INT),
			'metadata_json' => $qb->createNamedParameter($payload),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			return 'updated';
		}
		return 'added';
	}

	/**
	 * @param array<string,mixed> $extracted MetadataExtractionService output
	 * @return array<string,mixed> dock metadata fields
	 */
	private function bookMetadata(array $extracted): array
	{
		$identifiers = $extracted['identifiers'] ?? [];
		$isbn13 = null;
		if (is_array($identifiers)) {
			foreach ($identifiers as $identifier) {
				if (!is_array($identifier) || empty($identifier['verified'])) {
					continue;
				}
				$value = $identifier['canonicalIsbn13'] ?? $identifier['normalizedValue'] ?? null;
				if (is_string($value) && preg_match('/^\d{13}$/', $value) === 1) {
					$isbn13 = $value;
					break;
				}
			}
		}
		$authors = $extracted['authors'] ?? [];
		return array_filter([
			'title' => isset($extracted['title']) && $extracted['title'] !== '' ? (string)$extracted['title'] : null,
			'authors' => is_array($authors) && $authors !== [] ? array_values(array_map('strval', $authors)) : null,
			'series' => $extracted['series'] ?? null,
			'seriesIndex' => $extracted['seriesIndex'] ?? null,
			'publisher' => $extracted['publisher'] ?? null,
			'year' => $extracted['year'] ?? null,
			'language' => $extracted['language'] ?? null,
			'isbn13' => $isbn13,
			'description' => $extracted['description'] ?? null,
		], static fn($v): bool => $v !== null && $v !== '' && $v !== []);
	}

	/** @return array{0:?int,1:int} bookId, score */
	private function bestMatch(string $userId, int $libraryId, array $metadata): array
	{
		$candidates = $this->books->listBooks($userId, $libraryId, '', 200, 0);
		$bestId = null;
		$best = 0;
		foreach ($candidates as $candidate) {
			$isbn13 = null;
			foreach ($candidate['identifiers'] ?? [] as $identifier) {
				if (($identifier['type'] ?? '') === 'isbn13' && !empty($identifier['verified'])) {
					$isbn13 = (string)$identifier['value'];
					break;
				}
			}
			$year = null;
			if (isset($candidate['publishedAt']) && preg_match('/^(\d{4})/', (string)$candidate['publishedAt'], $m) === 1) {
				$year = (int)$m[1];
			}
			$result = $this->matchScore->score($metadata, [
				'title' => (string)($candidate['title'] ?? ''),
				'authors' => $candidate['authors'] ?? [],
				'year' => $year,
				'series' => $candidate['series'] ?? null,
				'isbn13' => $isbn13,
			]);
			if ($result['score'] > $best) {
				$best = $result['score'];
				$bestId = (int)$candidate['id'];
			}
		}
		return [$bestId, $best];
	}

	/**
	 * @param string $status all|hold|working|ready|error|filed|discarded
	 * @return list<array<string,mixed>>
	 */
	public function listItems(string $userId, int $dockId, string $status = 'all', string $query = '', int $limit = 50): array
	{
		$this->getDock($userId, $dockId);
		$limit = max(1, min(self::ITEM_PAGE, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('dock_id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
			->orderBy('updated_at', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($status !== 'all' && in_array($status, [DockRules::STATUS_HOLD, DockRules::STATUS_WORKING, DockRules::STATUS_READY, DockRules::STATUS_ERROR, DockRules::STATUS_FILED, DockRules::STATUS_DISCARDED], true)) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		$q = trim($query);
		if ($q !== '') {
			$qb->andWhere($qb->expr()->like($qb->func()->lower('name'), $qb->createNamedParameter('%' . $this->db->escapeLikeParameter(mb_strtolower($q)) . '%')));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalizeItem($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getItem(string $userId, int $itemId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalizeItem($row);
	}

	/**
	 * Edit the destination or the selected metadata overlay.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateItem(string $userId, int $itemId, array $fields): array
	{
		$item = $this->loadItem($userId, $itemId);
		$set = [];
		if (array_key_exists('destinationFileId', $fields)) {
			$dest = $this->intOrNull($fields['destinationFileId']);
			if ($dest !== null) {
				$this->files->resolveWritableFolder($userId, $dest);
			}
			$set['destination_file_id'] = $dest;
		}
		if (array_key_exists('selected', $fields) && is_array($fields['selected'])) {
			$clean = [];
			foreach (DockRules::FIELDS as $field) {
				if (isset($fields['selected'][$field]) && is_scalar($fields['selected'][$field]) || (isset($fields['selected'][$field]) && is_array($fields['selected'][$field]))) {
					$clean[$field] = $fields['selected'][$field];
				}
			}
			$set['selected_json'] = (string)json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		if ($set !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::DOCK_ITEMS);
			foreach ($set as $column => $value) {
				$qb->set($column, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
			}
			$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
		}
		return $this->getItem($userId, $itemId);
	}

	/**
	 * Merge the embedded/fetched layers into the selected overlay.
	 *
	 * @return array<string,mixed>
	 */
	public function applyItem(string $userId, int $itemId): array
	{
		$item = $this->loadItem($userId, $itemId);
		$layers = $item['metadata'] ?? [];
		$effective = DockRules::mergeMetadata(
			'safe_merge',
			is_array($layers['embedded'] ?? null) ? $layers['embedded'] : [],
			is_array($layers['local'] ?? null) ? $layers['local'] : [],
			is_array($layers['fetched'] ?? null) ? $layers['fetched'] : [],
			is_array($item['selected'] ?? null) ? $item['selected'] : [],
		);
		$set = ['selected_json' => (string)json_encode($effective, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => time()];
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)->set('selected_json', $qb->createNamedParameter($set['selected_json']))
			->set('updated_at', $qb->createNamedParameter($set['updated_at'], IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		return $this->getItem($userId, $itemId);
	}

	/** @return array<string,mixed> */
	public function retryItem(string $userId, int $itemId): array
	{
		$item = $this->loadItem($userId, $itemId);
		$dock = $this->getDock($userId, (int)$item['dockId']);
		$file = $this->files->resolveReadableFile($userId, (int)$item['fileId']);
		$this->evaluateFile($userId, $dock, $file);
		return $this->getItem($userId, $itemId);
	}

	/** @return array<string,mixed> */
	public function discardItem(string $userId, int $itemId): array
	{
		$item = $this->loadItem($userId, $itemId);
		if ($item['status'] === DockRules::STATUS_FILED) {
			throw new ValidationException('This book was already filed.', ['item' => 'filed']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)
			->set('status', $qb->createNamedParameter(DockRules::STATUS_DISCARDED))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'dock.discarded', 'dock_item', (string)$itemId, ['fileId' => (int)$item['fileId']]);
		return $this->getItem($userId, $itemId);
	}

	/**
	 * File one dock item into its destination library folder. Never overwrites,
	 * never invents bytes, and leaves an honest per-item error on failure.
	 *
	 * @return array{item:array<string,mixed>,bookId:?int,filed:bool}
	 */
	public function fileItem(string $userId, int $itemId): array
	{
		$item = $this->loadItem($userId, $itemId);
		if (in_array($item['status'], [DockRules::STATUS_FILED, DockRules::STATUS_DISCARDED], true)) {
			throw new ValidationException('This dock item is already closed.', ['item' => 'closed']);
		}
		$dock = $this->getDock($userId, (int)$item['dockId']);
		$library = $this->libraries->getLibrary($userId, (int)$dock['libraryId']);
		$destinationId = $item['destinationFileId'] ?? $dock['destinationFileId'] ?? (int)$library['rootFileId'];
		try {
			$destination = $this->files->resolveWritableFolder($userId, (int)$destinationId);
		} catch (NotFoundException) {
			$this->markError($userId, $itemId, 'no_permission');
			throw new ValidationException('You cannot write to the destination folder. A library manager can file it for you.', ['destination' => 'not_writable']);
		}
		try {
			$source = $this->files->resolveReadableFile($userId, (int)$item['fileId']);
		} catch (NotFoundException) {
			$this->markError($userId, $itemId, 'source_unavailable');
			throw new NotFoundException();
		}

		$effective = $this->effectiveMetadata($item);
		$name = $this->targetName($effective, (string)$item['name']);
		if ($destination->nodeExists($name)) {
			$this->markHold($userId, $itemId, DockRules::HOLD_PATH_TAKEN);
			return ['item' => $this->getItem($userId, $itemId), 'bookId' => null, 'filed' => false];
		}

		$created = null;
		try {
			$created = $destination->newFile($name);
			$stream = $this->files->openReadStream($source);
			try {
				$created->putContent($stream);
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			$expected = (int)$source->getSize();
			if ($expected > 0 && (int)$created->getSize() !== $expected) {
				throw new \RuntimeException('dock_copy_size_mismatch');
			}
			if (!$dock['keepOriginal']) {
				$source->delete();
			}
		} catch (\Throwable $e) {
			if ($created !== null) {
				try {
					$created->delete();
				} catch (\Throwable $cleanupError) {
					// best-effort: the original failure is rethrown; a leftover
					// partial copy is logged for operator cleanup.
					$this->logger->debug('BookCheck dock copy cleanup failed', ['errorClass' => $cleanupError::class]);
				}
			}
			$this->markError($userId, $itemId, $e::class);
			throw $e;
		}

		$newFileId = (int)$created->getId();
		$this->libraries->scanLibrary($userId, (int)$dock['libraryId'], 50);
		$newBook = $this->books->findByFileId($userId, $newFileId);
		$bookId = $newBook !== null ? (int)$newBook['id'] : null;
		if ($bookId !== null && $dock['joinMatching'] && $item['matchBookId'] !== null && (int)$item['matchBookId'] !== $bookId) {
			try {
				$this->merge->merge($userId, (int)$item['matchBookId'], [$bookId]);
				$bookId = (int)$item['matchBookId'];
			} catch (\Throwable $e) {
				$this->logger->warning('BookCheck dock join failed', ['errorClass' => $e::class]);
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)
			->set('status', $qb->createNamedParameter(DockRules::STATUS_FILED))
			->set('hold_reason', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			// The destination is the folder, not the produced file: a later
			// re-file of the same item must keep resolving the same target.
			->set('destination_file_id', $qb->createNamedParameter((int)$destination->getId(), IQueryBuilder::PARAM_INT))
			->set('filed_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'dock.filed', 'dock_item', (string)$itemId, ['fileId' => $newFileId, 'bookId' => $bookId, 'keptOriginal' => $dock['keepOriginal']]);
		return ['item' => $this->getItem($userId, $itemId), 'bookId' => $bookId, 'filed' => true];
	}

	/**
	 * Duplicate resolution for an item whose match exists in the library.
	 *
	 * @param string $resolution add_format|keep_both|discard|open
	 * @return array<string,mixed>
	 */
	public function resolveItem(string $userId, int $itemId, string $resolution): array
	{
		$item = $this->loadItem($userId, $itemId);
		if (!in_array($resolution, ['add_format', 'keep_both', 'discard', 'open'], true)) {
			throw new ValidationException('Choose how to resolve this duplicate.', ['resolution' => 'invalid']);
		}
		if ($resolution === 'discard') {
			return $this->discardItem($userId, $itemId);
		}
		if ($resolution === 'open') {
			if ($item['matchBookId'] === null) {
				throw new NotFoundException();
			}
			return $this->books->getBook($userId, (int)$item['matchBookId']);
		}
		$dock = $this->getDock($userId, (int)$item['dockId']);
		$fields = ['joinMatching' => $resolution === 'add_format'];
		$previousJoin = $dock['joinMatching'];
		$this->updateDock($userId, (int)$dock['id'], $fields);
		try {
			$result = $this->fileItem($userId, $itemId);
		} finally {
			$this->updateDock($userId, (int)$dock['id'], ['joinMatching' => $previousJoin]);
		}
		return $result;
	}

	/**
	 * @param list<int> $itemIds
	 * @return array{results:list<array<string,mixed>>}
	 */
	public function bulk(string $userId, int $dockId, string $action, array $itemIds): array
	{
		$this->getDock($userId, $dockId);
		$itemIds = array_slice(array_values(array_unique(array_map('intval', $itemIds))), 0, self::MAX_ITEMS);
		$results = [];
		foreach ($itemIds as $itemId) {
			try {
				$item = $this->loadItem($userId, $itemId);
				if ((int)$item['dockId'] !== $dockId) {
					throw new NotFoundException();
				}
				$results[] = match ($action) {
					'file' => $this->fileItem($userId, $itemId)['item'],
					'discard' => $this->discardItem($userId, $itemId),
					'apply' => $this->applyItem($userId, $itemId),
					'retry' => $this->retryItem($userId, $itemId),
					default => throw new ValidationException('Choose a valid bulk action.', ['action' => 'invalid']),
				};
			} catch (\Throwable $e) {
				$results[] = ['id' => $itemId, 'status' => 'error', 'error' => $e::class];
			}
		}
		return ['results' => $results];
	}

	/**
	 * FM-03 / AC-03-5: review queue for library managers. Only items whose
	 * source file the manager can actually read appear - the queue never
	 * leaks another user's file metadata (AC-FA-9).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function managerQueue(string $managerId, string $status = 'all', int $limit = 50): array
	{
		$this->requireManager($managerId);
		$limit = max(1, min(self::ITEM_PAGE, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.*')->selectAlias('d.name', 'dock_name')->selectAlias('d.user_id', 'owner_user_id')
			->from(Schema::DOCK_ITEMS, 'i')
			->innerJoin('i', Schema::DOCKS, 'd', $qb->expr()->eq('i.dock_id', 'd.id'))
			->where($qb->expr()->neq('i.user_id', $qb->createNamedParameter($managerId)))
			->orderBy('i.updated_at', 'DESC')
			->setMaxResults(200);
		if ($status !== 'all' && in_array($status, [DockRules::STATUS_HOLD, DockRules::STATUS_READY, DockRules::STATUS_ERROR], true)) {
			$qb->andWhere($qb->expr()->eq('i.status', $qb->createNamedParameter($status)));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			if (!$this->files->isFileAccessible($managerId, (int)$row['file_id'])) {
				continue;
			}
			$item = $this->normalizeItem($row, false);
			$item['ownerId'] = (string)$row['owner_user_id'];
			$item['dockName'] = (string)$row['dock_name'];
			$out[] = $item;
			if (count($out) >= $limit) {
				break;
			}
		}
		return $out;
	}

	/**
	 * File another user's dock item on their behalf. The manager must be able
	 * to read the source and write the destination through their own Files
	 * view; the source is never deleted (it is not the manager's file).
	 *
	 * @return array{item:array<string,mixed>,fileId:int}
	 */
	public function fileItemAsManager(string $managerId, int $itemId): array
	{
		$this->requireManager($managerId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$dockRow = $this->dockRow((int)$row['dock_id']);
		$ownerId = (string)$row['user_id'];
		$source = $this->files->resolveReadableFile($managerId, (int)$row['file_id']);
		$destinationId = $row['destination_file_id'] ?? $dockRow['destination_file_id'] ?? $this->libraryRootId((int)$dockRow['library_id']);
		$destination = $this->files->resolveWritableFolder($managerId, (int)$destinationId);
		$item = $this->normalizeItem($row, false);
		$name = $this->targetName($this->effectiveMetadata($item), (string)$row['name']);
		if ($destination->nodeExists($name)) {
			$this->markHold($ownerId, $itemId, DockRules::HOLD_PATH_TAKEN);
			return ['item' => $this->normalizeItem($row, false), 'fileId' => 0];
		}
		$created = $destination->newFile($name);
		$stream = $this->files->openReadStream($source);
		try {
			$created->putContent($stream);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
		$fileId = (int)$created->getId();
		$this->markFiled($ownerId, $itemId, $destinationId);
		$this->audit->log($managerId, 'dock.filed_for_user', 'dock_item', (string)$itemId, ['owner' => $ownerId, 'fileId' => $fileId]);
		return ['item' => $this->normalizeItem($row, false), 'fileId' => $fileId];
	}

	private function requireManager(string $userId): void
	{
		if (!$this->access->canManageLibrary($userId)) {
			throw new ForbiddenException('Library manager access is required.');
		}
	}

	/** @return array<string,mixed> raw dock row, not owner-scoped (manager path only) */
	private function dockRow(int $dockId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCKS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	private function libraryRootId(int $libraryId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('root_file_id')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$root = $result->fetchOne();
		$result->closeCursor();
		if ($root === false) {
			throw new NotFoundException();
		}
		return (int)$root;
	}

	private function markFiled(string $userId, int $itemId, int $destinationFolderId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)
			->set('status', $qb->createNamedParameter(DockRules::STATUS_FILED))
			->set('hold_reason', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('destination_file_id', $qb->createNamedParameter($destinationFolderId, IQueryBuilder::PARAM_INT))
			->set('filed_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return array<string,mixed> */
	private function loadItem(string $userId, int $itemId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalizeItem($row, false);
	}

	/** @return array<string,mixed>|null */
	private function findItemByFile(string $userId, int $dockId, int $fileId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::DOCK_ITEMS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('dock_id', $qb->createNamedParameter($dockId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function markHold(string $userId, int $itemId, string $reason): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)
			->set('status', $qb->createNamedParameter(DockRules::statusFor($reason)))
			->set('hold_reason', $qb->createNamedParameter($reason))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	private function markError(string $userId, int $itemId, string $error): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::DOCK_ITEMS)
			->set('status', $qb->createNamedParameter(DockRules::STATUS_ERROR))
			->set('error', $qb->createNamedParameter(mb_substr($error, 0, 1000)))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return array<string,mixed> */
	private function effectiveMetadata(array $item): array
	{
		$layers = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
		return DockRules::mergeMetadata(
			'safe_merge',
			is_array($layers['embedded'] ?? null) ? $layers['embedded'] : [],
			is_array($layers['local'] ?? null) ? $layers['local'] : [],
			is_array($layers['fetched'] ?? null) ? $layers['fetched'] : [],
			is_array($item['selected'] ?? null) ? $item['selected'] : [],
		);
	}

	/** @param array<string,mixed> $metadata */
	private function targetName(array $metadata, string $originalName): string
	{
		$extension = pathinfo($originalName, PATHINFO_EXTENSION);
		$title = trim((string)($metadata['title'] ?? ''));
		$authors = is_array($metadata['authors'] ?? null) ? array_values(array_filter(array_map('strval', $metadata['authors']))) : [];
		$base = $title !== '' ? $title : pathinfo($originalName, PATHINFO_FILENAME);
		if ($authors !== []) {
			$base .= ' - ' . $authors[0];
		}
		$safe = $this->upload->normalizeFilename($base . ($extension !== '' ? '.' . $extension : ''));
		return $safe !== '' ? $safe : $this->upload->normalizeFilename($originalName);
	}

	private function notifyDockReady(string $userId, int $count): void
	{
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp('bookcheck')
				->setUser($userId)
				->setDateTime(new \DateTime())
				->setSubject(BookNotifier::SUBJECT_DOCK_READY, ['count' => $count]);
			$this->notifications->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->debug('BookCheck dock notification skipped', ['errorClass' => $e::class]);
		}
	}

	private function intOrNull(mixed $value): ?int
	{
		if ($value === null || $value === '' || !is_numeric($value)) {
			return null;
		}
		$int = (int)$value;
		return $int > 0 ? $int : null;
	}

	/** @return array<string,mixed> */
	private function normalizeDock(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'rootFileId' => (int)$row['root_file_id'],
			'libraryId' => (int)$row['library_id'],
			'destinationFileId' => $row['destination_file_id'] !== null ? (int)$row['destination_file_id'] : null,
			'enabled' => (int)$row['enabled'] === 1,
			'autoFetch' => (int)$row['auto_fetch'] === 1,
			'autoFile' => (int)$row['auto_file'] === 1,
			'confidenceThreshold' => (int)$row['confidence_threshold'],
			'metadataMode' => (string)$row['metadata_mode'],
			'joinMatching' => (int)$row['join_matching'] === 1,
			'keepOriginal' => (int)$row['keep_original'] === 1,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	/** @return array<string,mixed> */
	private function normalizeItem(array $row, bool $withBook = true): array
	{
		$metadata = $this->decode($row['metadata_json'] ?? null);
		$selected = $this->decode($row['selected_json'] ?? null) ?? [];
		$item = [
			'id' => (int)$row['id'],
			'dockId' => (int)$row['dock_id'],
			'fileId' => (int)$row['file_id'],
			'name' => (string)$row['name'],
			'format' => (string)$row['format'],
			'size' => (int)$row['size'],
			'status' => (string)$row['status'],
			'holdReason' => $row['hold_reason'] !== null ? (string)$row['hold_reason'] : null,
			'matchScore' => $row['match_score'] !== null ? (int)$row['match_score'] : null,
			'matchBookId' => $row['match_book_id'] !== null ? (int)$row['match_book_id'] : null,
			'destinationFileId' => $row['destination_file_id'] !== null ? (int)$row['destination_file_id'] : null,
			'metadata' => $metadata,
			'selected' => $selected,
			'error' => $row['error'] !== null ? (string)$row['error'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'filedAt' => $row['filed_at'] !== null ? (int)$row['filed_at'] : null,
		];
		if ($withBook && $item['matchBookId'] !== null) {
			try {
				$book = $this->books->getBook((string)$row['user_id'], (int)$item['matchBookId']);
				$item['matchBook'] = ['id' => $book['id'], 'title' => $book['title'], 'authors' => $book['authors']];
			} catch (NotFoundException) {
				$item['matchBook'] = null;
			}
		}
		return $item;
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
