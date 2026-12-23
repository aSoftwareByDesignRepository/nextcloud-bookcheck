<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\AnnotationExporter;
use OCA\BookCheck\Util\AnnotationSyncItem;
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
	public function create(string $userId, int $bookId, string $kind, ?string $color, array $locator, ?string $quote, ?string $note, string $source = 'web', ?string $uuid = null): array {
		$this->books->getBook($userId, $bookId);
		$kind = $this->normalizeKind($kind);
		if ($quote !== null) $quote = mb_substr($quote, 0, 10000);
		if ($note !== null) $note = mb_substr($note, 0, 20000);
		if ($color !== null) $color = mb_substr($color, 0, 32);
		if ($quote === null && $note === null && $kind === 'note') {
			throw new ValidationException('Add a note or highlight text before saving.', ['note' => 'required']);
		}
		$uuid = $uuid !== null && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $uuid) === 1 ? $uuid : bin2hex(random_bytes(16));
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::ANNOTATIONS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'uuid' => $qb->createNamedParameter($uuid),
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

	/**
	 * FM-08 / AC-08-2: batch sync with per-item idempotency.
	 *
	 * The client uuid is the identity: a retried create/update/delete returns
	 * a stable outcome instead of a duplicate row. `baseUpdatedAt` is an
	 * optional CAS token; a stale edit returns the server row as a conflict
	 * and is never silently merged. A tombstoned item is not resurrected by a
	 * blind write.
	 *
	 * @param list<mixed> $items
	 * @return array{results:list<array<string,mixed>>}
	 */
	public function batch(string $userId, int $bookId, array $items): array {
		$this->books->getBook($userId, $bookId);
		$items = array_slice(array_values($items), 0, AnnotationSyncItem::MAX_ITEMS);
		$results = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				$results[] = ['uuid' => null, 'status' => 'error', 'error' => 'invalid'];
				continue;
			}
			$uuid = AnnotationSyncItem::uuid($item);
			if ($uuid === null) {
				$results[] = ['uuid' => null, 'status' => 'error', 'error' => 'invalid_uuid'];
				continue;
			}
			if (AnnotationSyncItem::op($item) === AnnotationSyncItem::DELETE) {
				$results[] = $this->batchDelete($userId, $bookId, $uuid);
				continue;
			}
			try {
				$results[] = $this->batchUpsert($userId, $bookId, $uuid, $item);
			} catch (ValidationException $e) {
				$results[] = ['uuid' => $uuid, 'status' => 'error', 'error' => 'invalid', 'fields' => $e->getFields()];
			}
		}
		return ['results' => $results];
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private function batchUpsert(string $userId, int $bookId, string $uuid, array $item): array {
		$existing = $this->findByUuid($userId, $uuid);
		$base = AnnotationSyncItem::baseUpdatedAt($item);
		if ($existing !== null) {
			if ($existing['deleted_at'] !== null) {
				return ['uuid' => $uuid, 'status' => 'deleted', 'id' => (int)$existing['id']];
			}
			if ($base !== null && $base !== (int)$existing['updated_at']) {
				return ['uuid' => $uuid, 'status' => 'conflict', 'id' => (int)$existing['id'], 'server' => $this->normalize($existing)];
			}
			$kind = $this->normalizeKind((string)($item['kind'] ?? $existing['kind']));
			$quote = isset($item['quote']) && is_string($item['quote']) ? mb_substr($item['quote'], 0, 10000) : $existing['quote'];
			$note = isset($item['note']) && is_string($item['note']) ? mb_substr($item['note'], 0, 20000) : $existing['note'];
			$color = isset($item['color']) && is_string($item['color']) ? mb_substr($item['color'], 0, 32) : $existing['color'];
			$locator = isset($item['locator']) && is_array($item['locator']) ? $item['locator'] : $this->decodeLocator($existing['locator_json'] ?? null);
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::ANNOTATIONS)
				->set('kind', $qb->createNamedParameter($kind))
				->set('quote', $qb->createNamedParameter($quote))
				->set('note', $qb->createNamedParameter($note))
				->set('color', $qb->createNamedParameter($color))
				->set('locator_json', $qb->createNamedParameter(json_encode($locator, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
				->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			return ['uuid' => $uuid, 'status' => 'updated', 'id' => (int)$existing['id']];
		}
		try {
			$created = $this->create(
				$userId,
				$bookId,
				(string)($item['kind'] ?? 'highlight'),
				isset($item['color']) && is_string($item['color']) ? $item['color'] : null,
				isset($item['locator']) && is_array($item['locator']) ? $item['locator'] : [],
				isset($item['quote']) && is_string($item['quote']) ? $item['quote'] : null,
				isset($item['note']) && is_string($item['note']) ? $item['note'] : null,
				isset($item['source']) && is_string($item['source']) ? $item['source'] : 'companion',
				$uuid,
			);
			return ['uuid' => $uuid, 'status' => 'created', 'id' => (int)$created['id']];
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// A concurrent retry won the insert: the uuid is the identity, so
			// report the existing row instead of a second annotation.
			$existing = $this->findByUuid($userId, $uuid);
			return ['uuid' => $uuid, 'status' => 'duplicate', 'id' => $existing !== null ? (int)$existing['id'] : null];
		}
	}

	/** @return array<string,mixed> */
	private function batchDelete(string $userId, int $bookId, string $uuid): array {
		$existing = $this->findByUuid($userId, $uuid);
		if ($existing === null || (int)$existing['book_id'] !== $bookId) {
			return ['uuid' => $uuid, 'status' => 'not_found'];
		}
		if ($existing['deleted_at'] !== null) {
			return ['uuid' => $uuid, 'status' => 'duplicate', 'id' => (int)$existing['id'], 'deleted' => true];
		}
		$this->delete($userId, (int)$existing['id']);
		return ['uuid' => $uuid, 'status' => 'deleted', 'id' => (int)$existing['id'], 'deleted' => true];
	}

	/** @return array<string,mixed>|null */
	private function findByUuid(string $userId, string $uuid): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::ANNOTATIONS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @return array<string,mixed> */
	private function decodeLocator(mixed $json): array {
		if (!is_string($json) || $json === '') {
			return [];
		}
		$decoded = json_decode($json, true);
		return is_array($decoded) ? $decoded : [];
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
		} catch (\Throwable $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Unique conflict means the tombstone already exists; fine.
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
			'uuid' => $row['uuid'] ?? null,
			'kind' => (string)$row['kind'],
			'color' => $row['color'] ?? null,
			'locator' => $locator,
			'quote' => $row['quote'] ?? null,
			'note' => $row['note'] ?? null,
			'source' => (string)($row['source'] ?? 'web'),
			'bookTitle' => isset($row['book_title']) ? (string)$row['book_title'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'deletedAt' => isset($row['deleted_at']) && $row['deleted_at'] !== null ? (int)$row['deleted_at'] : null,
		];
	}
}
