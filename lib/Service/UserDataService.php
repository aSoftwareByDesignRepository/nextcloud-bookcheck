<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\AnnotationExporter;
use OCA\BookCheck\Util\ExportSanitizer;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-25 / AC-25-3/4 / US-031: per-user export and erasure.
 *
 * Export contains only the requesting user's own data: no other member's
 * annotations/progress, no foreign shared-collection item metadata, no
 * secrets (SMTP/TTS/Hardcover tokens or webhook signing secrets are never
 * serialized). Erasure removes the user's app rows and owned shared
 * collections while leaving Nextcloud Files untouched.
 */
class UserDataService
{
	public const EXPORT_VERSION = 1;

	/**
	 * Tables whose rows belong to one user and are erased with that user.
	 * Shared caches (`bkc_file_meta`) and the security audit log are
	 * deliberately not in this list.
	 *
	 * @var list<string>
	 */
	public const USER_SCOPED_TABLES = [
		'bkc_libraries',
		'bkc_user_books',
		'bkc_progress',
		'bkc_sessions',
		'bkc_annotations',
		'bkc_annot_tomb',
		'bkc_preferences',
		'bkc_goals',
		'bkc_daily_stats',
		'bkc_conversion_jobs',
		'bkc_import_runs',
		'bkc_idempotency',
	];

	public function __construct(
		private IDBConnection $db,
		private AnnotationExporter $annotationExporter,
		private ExportSanitizer $sanitizer,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Build a ZIP export in a temp file. Caller streams it and deletes it.
	 *
	 * @return array{path:string,filename:string}
	 */
	public function export(string $userId): array
	{
		$tmp = tempnam(sys_get_temp_dir(), 'bkc-export-');
		if ($tmp === false) {
			throw new \RuntimeException('Export could not be prepared.');
		}
		@chmod($tmp, 0600);
		$zipPath = $tmp . '.zip';
		$zip = new \ZipArchive();
		try {
			if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
				throw new \RuntimeException('Export could not be prepared.');
			}

			$export = [
				'version' => self::EXPORT_VERSION,
				'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
				'app' => 'bookcheck',
				'books' => $this->rows('bkc_user_books', 'user_id', $userId, [
					'id', 'library_id', 'file_id', 'title', 'authors_json', 'format', 'status', 'created_at', 'updated_at',
				]),
				'progress' => $this->rows('bkc_progress', 'user_id', $userId),
				'sessions' => $this->rows('bkc_sessions', 'user_id', $userId),
				'annotations' => $this->rows('bkc_annotations', 'user_id', $userId),
				'annotationTombstones' => $this->rows('bkc_annot_tomb', 'user_id', $userId),
				'collections' => $this->collectionsExport($userId),
				'sharedCollectionMemberships' => $this->membershipsExport($userId),
				'goals' => $this->rows('bkc_goals', 'user_id', $userId),
				'dailyStats' => $this->rows('bkc_daily_stats', 'user_id', $userId),
				'preferences' => $this->rows('bkc_preferences', 'user_id', $userId),
				'conversionJobs' => $this->rows('bkc_conversion_jobs', 'user_id', $userId, [
					'id', 'book_id', 'source_format', 'target_format', 'engine', 'engine_version', 'status', 'error_code',
					'output_filename', 'output_size', 'destination_file_id', 'created_at', 'finished_at',
				]),
				'importRuns' => $this->rows('bkc_import_runs', 'user_id', $userId),
			];
			$zip->addFromString('bookcheck-export.json', (string)json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

			$annotations = $export['annotations'];
			$bookTitles = [];
			foreach ($export['books'] as $book) {
				$bookTitles[(int)$book['id']] = (string)$book['title'];
			}
			$md = "# BookCheck export\n\n";
			$csv = $this->sanitizer->csvRow(['id', 'book', 'kind', 'quote', 'note', 'source', 'created_at']);
			foreach ($annotations as $annotation) {
				$title = $bookTitles[(int)$annotation['book_id']] ?? '';
				$md .= '## ' . $this->sanitizer->markdownText($title !== '' ? $title : 'Book ' . (int)$annotation['book_id']) . "\n";
				if (!empty($annotation['quote'])) {
					$md .= '> ' . $this->sanitizer->markdownText((string)$annotation['quote']) . "\n";
				}
				if (!empty($annotation['note'])) {
					$md .= $this->sanitizer->markdownText((string)$annotation['note']) . "\n";
				}
				$md .= "\n";
				$csv .= $this->sanitizer->csvRow([
					(int)$annotation['id'], $title, (string)$annotation['kind'],
					(string)($annotation['quote'] ?? ''), (string)($annotation['note'] ?? ''),
					(string)($annotation['source'] ?? ''), (int)$annotation['created_at'],
				]);
			}
			$zip->addFromString('annotations.md', $md);
			$zip->addFromString('annotations.csv', $csv);

			$logCsv = $this->sanitizer->csvRow(['id', 'book_id', 'started_at', 'ended_at', 'seconds', 'client']);
			foreach ($export['sessions'] as $session) {
				$logCsv .= $this->sanitizer->csvRow([
					(int)$session['id'], (int)$session['book_id'], (int)$session['started_at'],
					$session['ended_at'] !== null ? (int)$session['ended_at'] : '',
					(int)$session['seconds'], (string)($session['client'] ?? ''),
				]);
			}
			$zip->addFromString('reading-log.csv', $logCsv);

			$zip->addFromString('README.txt', "BookCheck data export\n=====================\n\n"
				. "This archive contains your own BookCheck data: library index metadata, reading progress,\n"
				. "sessions, annotations, your collections and grants, goals and preferences.\n"
				. "It never contains other users' reading data, shared-collection items you cannot access,\n"
				. "or secret credentials. Your book files stay in Nextcloud Files.\n");
			$zip->close();
			@unlink($tmp);
			return ['path' => $zipPath, 'filename' => 'bookcheck-export-' . gmdate('Ymd') . '.zip'];
		} catch (\Throwable $e) {
			if (is_file($zipPath)) {
				@unlink($zipPath);
			}
			@unlink($tmp);
			throw $e;
		}
	}

	/**
	 * Delete the user's BookCheck data. Files are untouched.
	 *
	 * @return array<string,int> per-table deleted counts + owned collections
	 */
	public function erase(string $userId): array
	{
		$counts = [];
		$this->db->beginTransaction();
		try {
			// Owned collections (and everything anchored to them) first.
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from(Schema::COLLECTIONS)
				->where($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($userId)));
			$result = $qb->executeQuery();
			$ownedIds = array_map(static fn(array $r): int => (int)$r['id'], $result->fetchAll());
			$result->closeCursor();
			foreach ($ownedIds as $collectionId) {
				foreach ([Schema::COLLECTION_ITEMS, Schema::COLLECTION_GRANTS] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
						->executeStatement();
				}
			}
			if ($ownedIds !== []) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete(Schema::COLLECTIONS)
					->where($qb->expr()->in('id', $qb->createNamedParameter($ownedIds, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
			$counts['owned_collections'] = count($ownedIds);

			// The user's own direct grants/memberships in other people's collections.
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::COLLECTION_GRANTS)
				->where($qb->expr()->eq('principal_type', $qb->createNamedParameter('user')))
				->andWhere($qb->expr()->eq('principal_id', $qb->createNamedParameter($userId)))
				->executeStatement();

			foreach (self::USER_SCOPED_TABLES as $table) {
				$qb = $this->db->getQueryBuilder();
				$deleted = $qb->delete($table)
					->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
					->executeStatement();
				$counts[$table] = $deleted;
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->logger->error('BookCheck user erasure failed', ['errorClass' => $e::class]);
			throw $e;
		}
		$this->logger->info('BookCheck user data erased', ['userId' => $userId, 'counts' => $counts]);
		return $counts;
	}

	/**
	 * @param list<string>|null $columns
	 * @return list<array<string,mixed>>
	 */
	private function rows(string $table, string $userColumn, string $userId, ?array $columns = null): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($columns ?? '*')->from($table)
			->where($qb->expr()->eq($userColumn, $qb->createNamedParameter($userId)))
			->setMaxResults(10000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	/** @return array{owned:list<array<string,mixed>>,items:list<array<string,mixed>>,grants:list<array<string,mixed>>} */
	private function collectionsExport(string $userId): array
	{
		$collections = $this->rows(Schema::COLLECTIONS, 'owner_user_id', $userId, ['id', 'name', 'description', 'visibility', 'created_at', 'updated_at']);
		$ids = array_map(static fn(array $c): int => (int)$c['id'], $collections);
		if ($ids === []) {
			return ['owned' => [], 'items' => [], 'grants' => []];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select(['collection_id', 'file_id', 'position', 'added_at'])->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->in('collection_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$items = $result->fetchAll();
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select(['collection_id', 'principal_type', 'principal_id', 'role', 'granted_by', 'created_at'])->from(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->in('collection_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$grants = $result->fetchAll();
		$result->closeCursor();

		return ['owned' => $collections, 'items' => $items, 'grants' => $grants];
	}

	/**
	 * Collections shared with the user: only shelf metadata visible to them,
	 * never items or other members' data.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function membershipsExport(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select(['c.id', 'c.name', 'c.description', 'g.role'])
			->from(Schema::COLLECTION_GRANTS, 'g')
			->innerJoin('g', Schema::COLLECTIONS, 'c', $qb->expr()->eq('g.collection_id', 'c.id'))
			->where($qb->expr()->eq('g.principal_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('g.principal_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}
}
