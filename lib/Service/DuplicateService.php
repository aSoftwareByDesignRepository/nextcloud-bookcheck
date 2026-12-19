<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\DuplicateMatcher;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-04/FM-09: possible duplicate/edition groups in one user's own library.
 * Read-only: it never merges, moves or deletes anything.
 *
 * Evidence comes from the same fields the rest of the app trusts: verified
 * identifiers only (NN-18), per-file content fingerprints, normalized
 * title/author and fuzzy title similarity. Clustering is transitive, so a
 * chain of weak signals still becomes one reviewable group.
 */
class DuplicateService
{
	public function __construct(
		private IDBConnection $db,
		private DuplicateMatcher $matcher,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function groups(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.title', 'b.authors_json', 'b.format', 'b.status', 'b.file_id')
			->selectAlias('m.identifiers_json', 'identifiers_json')
			->selectAlias('m.series', 'series')
			->selectAlias('m.series_index', 'series_index')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.title', 'ASC')
			->addOrderBy('b.id', 'ASC')
			->setMaxResults(10000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		if (count($rows) < 2) {
			return [];
		}

		$fingerprints = $this->fingerprintsByBook($userId);
		$byId = [];
		$input = [];
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$authors = is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [];
			$identifiers = $this->decodeIdentifiers($row['identifiers_json'] ?? null);
			$byId[$id] = [
				'id' => $id,
				'title' => (string)$row['title'],
				'authors' => $authors,
				'format' => (string)$row['format'],
				'status' => (string)$row['status'],
				'series' => isset($row['series']) && $row['series'] !== null && $row['series'] !== '' ? (string)$row['series'] : null,
				'seriesIndex' => isset($row['series_index']) && $row['series_index'] !== null && is_numeric($row['series_index']) ? (float)$row['series_index'] : null,
			];
			$input[] = [
				'id' => $id,
				'title' => (string)$row['title'],
				'authors' => $authors,
				'identifiers' => $identifiers,
				'fingerprints' => $fingerprints[$id] ?? [],
			];
		}

		$out = [];
		foreach ($this->matcher->group($input) as $group) {
			$books = [];
			foreach ($group['books'] as $id) {
				if (isset($byId[$id])) {
					$books[] = $byId[$id];
				}
			}
			if (count($books) < 2) {
				continue;
			}
			$out[] = [
				'key' => $group['key'],
				'title' => $group['title'],
				'reason' => $group['reason'],
				'signals' => $group['signals'],
				'score' => $group['score'],
				'evidence' => $group['evidence'],
				'books' => $books,
			];
		}
		return $out;
	}

	/** @return array<int,list<string>> book id => fingerprints */
	private function fingerprintsByBook(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('book_id', 'fingerprint')->from(Schema::BOOK_FILES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNotNull('fingerprint'));
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$fingerprint = trim((string)($row['fingerprint'] ?? ''));
			if ($fingerprint !== '') {
				$out[(int)$row['book_id']][] = $fingerprint;
			}
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @return list<array{type:string,value:string,verified:bool}>
	 */
	private function decodeIdentifiers(mixed $json): array
	{
		$decoded = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $item) {
			if (!is_array($item)) {
				continue;
			}
			$value = $item['normalizedValue'] ?? $item['rawValue'] ?? null;
			if (!is_string($value) || trim($value) === '') {
				continue;
			}
			$out[] = [
				'type' => is_string($item['type'] ?? null) ? $item['type'] : 'id',
				'value' => trim($value),
				'verified' => (bool)($item['verified'] ?? false),
			];
		}
		return $out;
	}
}
