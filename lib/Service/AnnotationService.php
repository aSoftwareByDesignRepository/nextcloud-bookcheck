<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\AnnotationExporter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class AnnotationService {
	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private AnnotationExporter $exporter,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForBook(string $userId, int $bookId): array {
		$this->books->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->orderBy('created_at', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn($r) => $this->normalize($r), $rows);
	}

	/** @return list<array<string,mixed>> */
	public function listAll(string $userId, int $limit = 200): array {
		$limit = max(1, min(500, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.*', 'b.title AS book_title')
			->from(Schema::ANNOTATIONS, 'a')
			->leftJoin('a', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('a.book_id', 'b.id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId))
			))
			->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('a.deleted_at'))
			->orderBy('a.updated_at', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$n = $this->normalize($row);
			$n['bookTitle'] = (string)($row['book_title'] ?? '');
			$out[] = $n;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $locator
	 * @return array<string,mixed>
	 */
	public function create(string $userId, int $bookId, string $kind, ?string $color, array $locator, ?string $quote, ?string $note, string $source = 'web'): array {
		$this->books->getBook($userId, $bookId);
		$kind = $this->normalizeKind($kind);
		if ($quote !== null) $quote = mb_substr($quote, 0, 10000);
		if ($note !== null) $note = mb_substr($note, 0, 20000);
		if ($color !== null) $color = mb_substr($color, 0, 32);
		if ($quote === null && $note === null && $kind === 'note') {
			throw new ValidationException('Add a note or highlight text before saving.', ['note' => 'required']);
		}
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::ANNOTATIONS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'kind' => $qb->createNamedParameter($kind),
			'color' => $qb->createNamedParameter($color),
			'locator_json' => $qb->createNamedParameter(json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
			'quote' => $qb->createNamedParameter($quote),
			'note' => $qb->createNamedParameter($note),
			'source' => $qb->createNamedParameter(mb_substr($source, 0, 32)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		return $this->get($userId, $id);
	}

	/** @return array<string,mixed> */
	public function get(string $userId, int $annotationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($annotationId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false || $row['deleted_at'] !== null) {
			throw new NotFoundException();
		}
		return $this->normalize($row);
	}

	public function delete(string $userId, int $annotationId): void {
		$ann = $this->get($userId, $annotationId);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::ANNOTATIONS)
			->set('deleted_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($annotationId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		// tombstone for sync
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::ANNOTATION_TOMBSTONES)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'annotation_id' => $qb->createNamedParameter($annotationId, IQueryBuilder::PARAM_INT),
				'book_id' => $qb->createNamedParameter((int)$ann['bookId'], IQueryBuilder::PARAM_INT),
				'deleted_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'source' => $qb->createNamedParameter('web'),
			])->executeStatement();
		} catch (\Throwable) {
			// unique conflict means tombstone already exists; fine.
		}
	}

	/**
	 * Export annotations as Markdown/JSON/CSV (formula-safe, HTML-escaped).
	 * @return array{filename:string,contentType:string,body:string}
	 */
	public function export(string $userId, int $bookId, string $format = 'md'): array {
		$book = $this->books->getBook($userId, $bookId);
		$items = $this->listForBook($userId, $bookId);
		return match (strtolower($format)) {
			'json' => $this->exporter->json((string)$book['title'], $items),
			'csv' => $this->exporter->csv((string)$book['title'], $items),
			default => $this->exporter->markdown((string)$book['title'], $items),
		};
	}

	/**
	 * @return array{filename:string,contentType:string,body:string}
	 */
	public function exportMarkdown(string $userId, int $bookId): array {
		return $this->export($userId, $bookId, 'md');
	}

	private function normalizeKind(string $kind): string {
		$allowed = ['highlight', 'note', 'bookmark'];
		return in_array($kind, $allowed, true) ? $kind : 'highlight';
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize(array $row): array {
		$locator = null;
		if (isset($row['locator_json']) && is_string($row['locator_json']) && $row['locator_json'] !== '') {
			$d = json_decode($row['locator_json'], true);
			$locator = is_array($d) ? $d : null;
		}
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'kind' => (string)$row['kind'],
			'color' => $row['color'] ?? null,
			'locator' => $locator,
			'quote' => $row['quote'] ?? null,
			'note' => $row['note'] ?? null,
			'source' => (string)($row['source'] ?? 'web'),
			'bookTitle' => isset($row['book_title']) ? (string)$row['book_title'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
