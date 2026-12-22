<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ClippingsMatcher;
use OCA\BookCheck\Util\KindleClippingsParser;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-08 / AC-08-7…9 / NFR-37: Kindle `My Clippings.txt` preview + commit.
 *
 * Clipping text is user data: this service never logs it, never sends it to
 * providers/AI/LearnCheck, and stores only counts/reasons in import runs.
 * Matching is limited to the requester's own accessible index rows.
 */
class ClippingsImportService
{
	public const MAX_BYTES = KindleClippingsParser::DEFAULT_MAX_BYTES;
	public const MAX_ENTRIES = KindleClippingsParser::DEFAULT_MAX_ENTRIES;

	public function __construct(
		private IDBConnection $db,
		private KindleClippingsParser $parser,
		private ClippingsMatcher $matcher,
		private AuditService $audit,
	) {
	}

	/**
	 * @return array{
	 *   books:list<array<string,mixed>>,
	 *   ambiguous:list<array<string,mixed>>,
	 *   unmatched:list<array<string,mixed>>,
	 *   stats:array<string,mixed>
	 * }
	 */
	public function preview(string $userId, string $content): array
	{
		$parsed = $this->parse($content);
		$match = $this->matcher->match($parsed['entries'], $this->accessibleCandidates($userId));

		$books = [];
		foreach ($match['matched'] as $group) {
			$grouped = $this->parser->groupBookEntries($group['entries']);
			$books[] = [
				'groupKey' => $this->groupKey($group['title'], $group['author']),
				'bookId' => $group['bookId'],
				'title' => $group['title'],
				'author' => $group['author'],
				'entries' => count($group['entries']),
				'new' => count($grouped['keep']),
				'duplicates' => $grouped['duplicates'],
				'merged' => $grouped['merged'],
				'notesAttached' => $grouped['notesAttached'],
				'standaloneNotes' => $grouped['standaloneNotes'],
			];
		}

		$ambiguous = [];
		foreach ($match['ambiguous'] as $group) {
			$ambiguous[] = [
				'groupKey' => $this->groupKey($group['title'], $group['author']),
				'title' => $group['title'],
				'author' => $group['author'],
				'entries' => count($group['entries']),
				'candidateBookIds' => $group['candidateBookIds'],
			];
		}

		$unmatched = [];
		foreach ($match['unmatched'] as $group) {
			$unmatched[] = [
				'groupKey' => $this->groupKey($group['title'], $group['author']),
				'title' => $group['title'],
				'author' => $group['author'],
				'entries' => count($group['entries']),
			];
		}

		return [
			'books' => $books,
			'ambiguous' => $ambiguous,
			'unmatched' => $unmatched,
			'stats' => $parsed['stats'],
		];
	}

	/**
	 * @param array<string,int> $assignments groupKey => bookId for ambiguous/unmatched groups
	 * @return array<string,mixed> counts only (never clipping text)
	 */
	public function commit(string $userId, string $content, array $assignments = [], bool $reimportDeleted = false): array
	{
		$parsed = $this->parse($content);
		$candidates = $this->accessibleCandidates($userId);
		$candidateIds = [];
		foreach ($candidates as $candidate) {
			$candidateIds[$candidate['id']] = true;
		}
		$match = $this->matcher->match($parsed['entries'], $candidates);

		$groups = [];
		foreach ($match['matched'] as $group) {
			$groups[] = ['bookId' => $group['bookId'], 'entries' => $group['entries']];
		}
		$skippedUnmatched = 0;
		$skippedAmbiguous = 0;
		foreach (['ambiguous' => &$skippedAmbiguous, 'unmatched' => &$skippedUnmatched] as $bucket => &$skipCounter) {
			foreach ($match[$bucket] as $group) {
				$key = $this->groupKey($group['title'], $group['author']);
				$assigned = $assignments[$key] ?? null;
				if ($assigned === null) {
					$skipCounter++;
					continue;
				}
				$assigned = (int)$assigned;
				// The assignment must still be one of the requester's accessible books.
				if (!isset($candidateIds[$assigned])) {
					throw new NotFoundException();
				}
				$groups[] = ['bookId' => $assigned, 'entries' => $group['entries']];
			}
		}
		unset($skipCounter, $bucket);

		$counts = [
			'created' => 0,
			'duplicates' => 0,
			'tombstoned' => 0,
			'merged' => 0,
			'notesAttached' => 0,
			'skippedUnmatched' => $skippedUnmatched,
			'skippedAmbiguous' => $skippedAmbiguous,
			'malformed' => (int)($parsed['stats']['malformed'] ?? 0),
			'limitNotices' => (int)($parsed['stats']['limitNotices'] ?? 0),
		];

		$this->db->beginTransaction();
		try {
			foreach ($groups as $group) {
				$grouped = $this->parser->groupBookEntries($group['entries']);
				$counts['merged'] += $grouped['merged'];
				$counts['notesAttached'] += $grouped['notesAttached'];
				foreach ($grouped['keep'] as $entry) {
					$outcome = $this->insertEntry($userId, (int)$group['bookId'], $entry, $reimportDeleted);
					$counts[$outcome]++;
				}
			}
			$this->recordImportRun($userId, 'kindle-clippings', $counts);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$this->audit->log($userId, 'clippings.imported', 'import', 'kindle-clippings', [
			'created' => $counts['created'],
			'duplicates' => $counts['duplicates'],
			'tombstoned' => $counts['tombstoned'],
		]);
		return $counts;
	}

	/**
	 * @param array<string,mixed> $entry
	 * @return 'created'|'duplicates'|'tombstoned'
	 */
	private function insertEntry(string $userId, int $bookId, array $entry, bool $reimportDeleted): string
	{
		$fingerprint = $this->parser->fingerprint($entry);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'deleted_at')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('source_fingerprint', $qb->createNamedParameter($fingerprint)));
		$result = $qb->executeQuery();
		$existing = $result->fetch();
		$result->closeCursor();
		if ($existing !== false) {
			if ($existing['deleted_at'] !== null && $reimportDeleted) {
				$qb = $this->db->getQueryBuilder();
				$qb->update(Schema::ANNOTATIONS)
					->set('deleted_at', $qb->createNamedParameter(null, IQueryBuilder::PARAM_INT))
					->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
				return 'created';
			}
			return $existing['deleted_at'] !== null ? 'tombstoned' : 'duplicates';
		}

		$note = isset($entry['attachedNotes']) && is_array($entry['attachedNotes'])
			? implode("\n\n", array_map(static fn(array $n): string => (string)($n['content'] ?? ''), $entry['attachedNotes']))
			: null;
		$isNote = $entry['kind'] === KindleClippingsParser::KIND_NOTE;

		$locator = [
			'kind' => 'kindle-clippings',
			'pageRaw' => (string)($entry['pageRaw'] ?? ''),
			'locationStart' => $entry['locationStart'] ?? null,
			'locationEnd' => $entry['locationEnd'] ?? null,
			'dateRaw' => (string)($entry['dateRaw'] ?? ''),
			'dateCertainty' => $entry['dateCertainty'] ?? null,
			'block' => $entry['block'] ?? null,
		];

		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::ANNOTATIONS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'uuid' => $qb->createNamedParameter(bin2hex(random_bytes(16))),
				'kind' => $qb->createNamedParameter($isNote ? 'note' : ($entry['kind'] === KindleClippingsParser::KIND_BOOKMARK ? 'bookmark' : 'highlight')),
				'color' => $qb->createNamedParameter(null),
				'locator_json' => $qb->createNamedParameter(json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
				'quote' => $qb->createNamedParameter($isNote ? null : mb_substr((string)($entry['content'] ?? ''), 0, 10000)),
				'note' => $qb->createNamedParameter($isNote ? mb_substr((string)($entry['content'] ?? ''), 0, 20000) : ($note !== null && $note !== '' ? mb_substr($note, 0, 20000) : null)),
				'source' => $qb->createNamedParameter('kindle-clippings'),
				'source_fingerprint' => $qb->createNamedParameter($fingerprint),
				'approximate' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			return 'created';
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// INV-7: concurrent re-import → idempotent duplicate.
			return 'duplicates';
		}
	}

	/**
	 * @return array{entries:list<array<string,mixed>>,stats:array<string,mixed>}
	 */
	private function parse(string $content): array
	{
		if (strlen($content) > self::MAX_BYTES) {
			throw new ValidationException('This clippings file is too large (limit 10 MB).', ['file' => 'too_large']);
		}
		$parsed = $this->parser->parse($content, self::MAX_BYTES, self::MAX_ENTRIES);
		return ['entries' => $parsed['entries'], 'stats' => $parsed['stats']];
	}

	/**
	 * The requester's own accessible books only.
	 *
	 * @return list<array{id:int,title:string,authors:list<string>}>
	 */
	private function accessibleCandidates(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.title', 'b.authors_json')->from(Schema::USER_BOOKS, 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.id', 'ASC')
			->setMaxResults(5000);
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$out[] = [
				'id' => (int)$row['id'],
				'title' => (string)$row['title'],
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/** @param array<string,mixed> $counts */
	private function recordImportRun(string $userId, string $kind, array $counts): void
	{
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::IMPORT_RUNS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'kind' => $qb->createNamedParameter($kind),
			'status' => $qb->createNamedParameter('done'),
			// Counts only: never clipping text.
			'counts_json' => $qb->createNamedParameter(json_encode($counts, JSON_UNESCAPED_UNICODE)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'finished_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	private function groupKey(string $title, string $author): string
	{
		return $this->matcher->normalize($title) . '|' . $this->matcher->normalize($author);
	}
}
