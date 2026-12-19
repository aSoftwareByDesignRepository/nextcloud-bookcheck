<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\SmartScopeEvaluator;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-09: saved rule-based live shelves. Results are always evaluated against
 * the requester's own index rows, so a scope can never reveal another user's
 * books. Smart scopes stay owner-only in 1.0 (never shared).
 */
class SmartScopeService
{
	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private SmartScopeEvaluator $evaluator,
		private AuditService $audit,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listScopes(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::SMART_SCOPES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalize($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getScope(string $userId, int $scopeId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::SMART_SCOPES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($scopeId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalize($row);
	}

	/** @return array<string,mixed> */
	public function createScope(string $userId, string $name, mixed $rules): array
	{
		$name = $this->validName($name);
		$canonical = $this->canonicalRules($rules);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::SMART_SCOPES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($name),
			'rules_json' => $qb->createNamedParameter(json_encode($canonical, JSON_UNESCAPED_UNICODE)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'smart_scope.created', 'smart_scope', (string)$id, []);
		return $this->getScope($userId, $id);
	}

	/** @return array<string,mixed> */
	public function updateScope(string $userId, int $scopeId, array $fields): array
	{
		$this->getScope($userId, $scopeId);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::SMART_SCOPES);
		if (array_key_exists('name', $fields)) {
			$qb->set('name', $qb->createNamedParameter($this->validName((string)$fields['name'])));
		}
		if (array_key_exists('rules', $fields)) {
			$qb->set('rules_json', $qb->createNamedParameter(json_encode($this->canonicalRules($fields['rules']), JSON_UNESCAPED_UNICODE)));
		}
		$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($scopeId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'smart_scope.updated', 'smart_scope', (string)$scopeId, []);
		return $this->getScope($userId, $scopeId);
	}

	public function deleteScope(string $userId, int $scopeId): void
	{
		$this->getScope($userId, $scopeId);
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::SMART_SCOPES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($scopeId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'smart_scope.deleted', 'smart_scope', (string)$scopeId, []);
	}

	/**
	 * @return array{total:int,books:list<array<string,mixed>>}
	 */
	public function results(string $userId, int $scopeId, int $limit = 100, int $offset = 0): array
	{
		$scope = $this->getScope($userId, $scopeId);
		$rules = $this->canonicalRules($scope['rules']);
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);

		$matched = [];
		foreach ($this->candidateBooks($userId) as $book) {
			if ($this->evaluator->matches($rules, $book)) {
				$matched[] = $book;
			}
		}
		return [
			'total' => count($matched),
			'books' => array_slice(array_map(fn(array $b): array => $this->publicBook($b), $matched), $offset, $limit),
		];
	}

	/**
	 * Live preview while editing rules (bounded).
	 *
	 * @return array{total:int,books:list<array<string,mixed>>}
	 */
	public function preview(string $userId, mixed $rules, int $limit = 20): array
	{
		$canonical = $this->canonicalRules($rules);
		$matched = [];
		foreach ($this->candidateBooks($userId) as $book) {
			if ($this->evaluator->matches($canonical, $book)) {
				$matched[] = $book;
			}
		}
		return [
			'total' => count($matched),
			'books' => array_slice(array_map(fn(array $b): array => $this->publicBook($b), $matched), 0, max(1, min(50, $limit))),
		];
	}

	/**
	 * The requester's own accessible index rows joined to metadata + progress.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function candidateBooks(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.library_id', 'b.format', 'b.status', 'b.authors_json', 'b.title', 'b.created_at')
			->selectAlias('m.language', 'language')
			->selectAlias('m.published_at', 'published_at')
			->selectAlias('m.page_count', 'page_count')
			->selectAlias('m.series', 'series')
			->selectAlias('p.percent', 'percent')
			->selectAlias('p.started_at', 'started_at')
			->selectAlias('p.finished_at', 'finished_at')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->leftJoin('b', Schema::PROGRESS, 'p', $qb->expr()->andX(
				$qb->expr()->eq('p.book_id', 'b.id'),
				$qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)),
			))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.updated_at', 'DESC')
			->setMaxResults(5000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$out = [];
		foreach ($rows as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$published = (string)($row['published_at'] ?? '');
			$out[] = [
				'id' => (int)$row['id'],
				'title' => (string)$row['title'],
				'libraryId' => (int)$row['library_id'],
				'format' => (string)$row['format'],
				'status' => (string)$row['status'],
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
				'language' => $row['language'] !== null ? (string)$row['language'] : null,
				'series' => $row['series'] !== null ? (string)$row['series'] : null,
				'year' => preg_match('/(\d{4})/', $published, $ym) === 1 ? (int)$ym[1] : null,
				'percent' => $row['percent'] !== null ? (float)$row['percent'] : null,
				'pageCount' => $row['page_count'] !== null ? (int)$row['page_count'] : null,
				'addedAt' => (int)$row['created_at'],
				'startedAt' => $row['started_at'] !== null ? (int)$row['started_at'] : null,
				'finishedAt' => $row['finished_at'] !== null ? (int)$row['finished_at'] : null,
				'issueYear' => null,
			];
		}
		return $out;
	}

	/** @param array<string,mixed> $book @return array<string,mixed> */
	private function publicBook(array $book): array
	{
		return [
			'id' => $book['id'],
			'title' => $book['title'],
			'authors' => $book['authors'],
			'format' => $book['format'],
			'status' => $book['status'],
			'language' => $book['language'],
			'year' => $book['year'],
			'percent' => $book['percent'],
			'pageCount' => $book['pageCount'],
		];
	}

	/** @return array<string,mixed> */
	private function canonicalRules(mixed $rules): array
	{
		if (is_string($rules)) {
			$decoded = json_decode($rules, true);
			$rules = is_array($decoded) ? $decoded : null;
		}
		try {
			return $this->evaluator->validate($rules);
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException('These filter rules are not valid. Check each rule and try again.', ['rules' => $e->getMessage()]);
		}
	}

	private function validName(string $name): string
	{
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give the smart scope a name (up to 255 characters).', ['name' => 'invalid']);
		}
		return $name;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize(array $row): array
	{
		$rules = json_decode((string)($row['rules_json'] ?? 'null'), true);
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'rules' => is_array($rules) ? $rules : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
