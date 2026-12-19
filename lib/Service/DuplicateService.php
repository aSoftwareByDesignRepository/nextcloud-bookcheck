<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\WorkKey;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-04/FM-09: possible duplicate/edition groups in one user's own library.
 * Read-only: it never merges or deletes anything. Grouping uses the shared
 * WorkKey rule (normalized title + first author; never a bare title).
 */
class DuplicateService {
	public function __construct(
		private IDBConnection $db,
		private WorkKey $workKey,
	) {
	}

	/**
	 * @return list<array{key:string,title:string,books:list<array<string,mixed>>}>
	 */
	public function groups(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.title', 'b.authors_json', 'b.format', 'b.status', 'b.hidden')
			->from(Schema::USER_BOOKS, 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.title', 'ASC')
			->addOrderBy('b.id', 'ASC')
			->setMaxResults(10000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$groups = [];
		foreach ($rows as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$firstAuthor = is_array($authors) && isset($authors[0]) && is_string($authors[0]) ? $authors[0] : '';
			$key = $this->workKey->key(null, (string)$row['title'], $firstAuthor);
			$groups[$key][] = [
				'id' => (int)$row['id'],
				'title' => (string)$row['title'],
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
				'format' => (string)$row['format'],
				'status' => (string)$row['status'],
			];
		}
		$out = [];
		foreach ($groups as $key => $books) {
			if (count($books) < 2) {
				continue;
			}
			$out[] = ['key' => $key, 'title' => $books[0]['title'], 'books' => $books];
		}
		usort($out, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
		return $out;
	}
}
