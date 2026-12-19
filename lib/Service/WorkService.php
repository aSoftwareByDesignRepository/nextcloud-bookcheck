<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\WorkKey;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-04/FM-09: group the requester's books into works with editions.
 *
 * Only the caller's own index rows participate; grouping never crosses users.
 * Primary edition is chosen by the documented format priority.
 */
class WorkService
{
	public function __construct(
		private IDBConnection $db,
		private WorkKey $workKey,
	) {
	}

	/**
	 * @return list<array{workKey:string,title:string,authors:list<string>,primaryBookId:?int,editions:list<array{bookId:int,fileId:int,format:string,status:string,primary:bool}>}>
	 */
	public function listWorks(string $userId, int $limit = 50): array
	{
		$limit = max(1, min(200, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.file_id', 'b.title', 'b.authors_json', 'b.format', 'b.status')
			->selectAlias('m.identifiers_json', 'identifiers_json')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.title', 'ASC')
			->setMaxResults(5000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$groups = [];
		foreach ($rows as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$authors = is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [];
			$isbn = $this->verifiedIsbn($row['identifiers_json'] ?? null);
			$key = $this->workKey->key($isbn, (string)$row['title'], $authors[0] ?? '');
			if (!isset($groups[$key])) {
				$groups[$key] = [
					'workKey' => $key,
					'title' => (string)$row['title'],
					'authors' => $authors,
					'primaryBookId' => null,
					'editions' => [],
				];
			}
			$groups[$key]['editions'][] = [
				'bookId' => (int)$row['id'],
				'fileId' => (int)$row['file_id'],
				'format' => (string)$row['format'],
				'status' => (string)$row['status'],
				'primary' => false,
			];
		}

		$out = [];
		foreach ($groups as $group) {
			$primary = $this->workKey->primaryEditionId(array_map(
				static fn(array $e): array => ['bookId' => $e['bookId'], 'format' => $e['format']],
				$group['editions'],
			));
			$group['primaryBookId'] = $primary;
			foreach ($group['editions'] as $i => $edition) {
				$group['editions'][$i]['primary'] = $edition['bookId'] === $primary;
			}
			$out[] = $group;
		}
		usort($out, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
		return array_slice($out, 0, $limit);
	}

	/**
	 * First verified canonical ISBN-13 from stored identifier evidence.
	 *
	 * @param mixed $identifiersJson
	 */
	private function verifiedIsbn(mixed $identifiersJson): ?string
	{
		if (!is_string($identifiersJson) || $identifiersJson === '') {
			return null;
		}
		$records = json_decode($identifiersJson, true);
		if (!is_array($records)) {
			return null;
		}
		foreach ($records as $record) {
			if (!is_array($record) || empty($record['verified'])) {
				continue;
			}
			$canonical = $record['canonicalIsbn13'] ?? null;
			if (is_string($canonical) && $canonical !== '') {
				return $canonical;
			}
		}
		return null;
	}
}
