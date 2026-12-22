<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\FacetAggregator;
use OCA\BookCheck\Util\ReadingStatus;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class BookService {
	public function __construct(
		private IDBConnection $db,
		private FileAccessService $files,
		private BookFileService $bookFiles,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listBooks(string $userId, ?int $libraryId = null, string $query = '', int $limit = 100, int $offset = 0, bool $includeHidden = false, bool $needsAttention = false, array $facets = [], string $sort = 'recent'): array {
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.*', 'm.scan_status', 'm.scan_error', 'm.cover_file_id', 'm.series', 'm.series_index', 'm.identifiers_json', 'm.published_at')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->setMaxResults($limit)
			->setFirstResult($offset);
		[$orderColumn, $orderDirection] = match ($sort) {
			'title' => ['b.title', 'ASC'],
			'title_desc' => ['b.title', 'DESC'],
			'author' => ['b.authors_json', 'ASC'],
			'author_desc' => ['b.authors_json', 'DESC'],
			'series' => ['m.series', 'ASC'],
			'series_desc' => ['m.series', 'DESC'],
			default => ['b.updated_at', 'DESC'],
		};
		$qb->orderBy($orderColumn, $orderDirection)->addOrderBy('b.id', 'ASC');
		if (!$includeHidden) {
			$qb->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		$this->attentionFilter($qb, $needsAttention);
		$this->facetFilter($qb, $facets);
		if ($libraryId !== null && $libraryId > 0) {
			$qb->andWhere($qb->expr()->eq('b.library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)));
		}
		$q = trim($query);
		if ($q !== '') {
			$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($q)) . '%';
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->like($qb->func()->lower('b.title'), $qb->createNamedParameter($like)),
				$qb->expr()->like($qb->func()->lower('b.authors_json'), $qb->createNamedParameter($like)),
			));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[] = $this->normalizeBook($row);
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public function getBook(string $userId, int $bookId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.*', 'm.scan_status', 'm.scan_error', 'm.cover_file_id', 'm.etag', 'm.mime', 'm.size', 'm.series', 'm.series_index', 'm.language', 'm.publisher', 'm.published_at', 'm.description', 'm.identifiers_json', 'm.page_count')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$book = $this->normalizeBook($row);
		$book['formats'] = $this->bookFiles->listForBook($userId, $bookId);
		return $book;
	}

	/**
	 * Resolve the actual readable Nextcloud File for a book. Enforces access at serve time (INV-2/AC-FA-1).
	 */
	public function resolveReadableBookFile(string $userId, int $bookId): array {
		$book = $this->getBook($userId, $bookId);
		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
		return [$book, $file];
	}

	/** Count rows for pagination (same filters as listBooks). */
	public function countBooks(string $userId, ?int $libraryId = null, string $query = '', bool $includeHidden = false, bool $needsAttention = false, array $facets = []): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('b.id'))->from(Schema::USER_BOOKS, 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		if (!$includeHidden) {
			$qb->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		$this->attentionFilter($qb, $needsAttention);
		$this->facetFilter($qb, $facets);
		if ($libraryId !== null && $libraryId > 0) {
			$qb->andWhere($qb->expr()->eq('b.library_id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)));
		}
		$q = trim($query);
		if ($q !== '') {
			$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($q)) . '%';
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->like($qb->func()->lower('b.title'), $qb->createNamedParameter($like)),
				$qb->expr()->like($qb->func()->lower('b.authors_json'), $qb->createNamedParameter($like)),
			));
		}
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Random selection over the user's index (id sample in PHP keeps it
	 * portable across MariaDB/PostgreSQL).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function randomBooks(string $userId, int $limit): array {
		$limit = max(1, min(200, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::USER_BOOKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map(static fn(array $r): int => (int)$r['id'], $result->fetchAll());
		$result->closeCursor();
		if ($ids === []) {
			return [];
		}
		shuffle($ids);
		return $this->booksByIds($userId, array_slice($ids, 0, $limit));
	}

	/**
	 * Fetch books by id, preserving the requester's ownership filter.
	 *
	 * @param list<int> $ids
	 * @return list<array<string,mixed>>
	 */
	public function booksByIds(string $userId, array $ids): array {
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.*', 'm.scan_status', 'm.scan_error', 'm.cover_file_id')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('b.id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$byId = [];
		foreach ($rows as $row) {
			$book = $this->normalizeBook($row);
			$byId[$book['id']] = $book;
		}
		$out = [];
		foreach ($ids as $id) {
			if (isset($byId[$id])) {
				$out[] = $byId[$id];
			}
		}
		return $out;
	}

	/** @return array<string,mixed>|null the caller's own index row for a file, or null when inaccessible */
	public function findByFileId(string $userId, int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.*', 'm.scan_status', 'm.scan_error', 'm.cover_file_id', 'm.etag', 'm.mime', 'm.size')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalizeBook($row);
	}

	/**
	 * Accessible-book search for sibling pickers (title, author or identifier).
	 *
	 * @return list<array{id:int,fileId:int,title:string,authors:list<string>,format:string}>
	 */
	public function searchForPicker(string $userId, string $term, int $limit = 20): array {
		$limit = max(1, min(50, $limit));
		$term = trim($term);
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.file_id', 'b.title', 'b.authors_json', 'b.format')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('b.title', 'ASC')
			->setMaxResults($limit);
		if ($term !== '') {
			$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($term)) . '%';
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->like($qb->func()->lower('b.title'), $qb->createNamedParameter($like)),
				$qb->expr()->like($qb->func()->lower('b.authors_json'), $qb->createNamedParameter($like)),
				$qb->expr()->like($qb->func()->lower('m.identifiers_json'), $qb->createNamedParameter($like)),
			));
		}
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$out[] = [
				'id' => (int)$row['id'],
				'fileId' => (int)$row['file_id'],
				'title' => (string)$row['title'],
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
				'format' => (string)$row['format'],
			];
		}
		return $out;
	}

	/** @return list<string> */
	public function distinctAuthors(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('authors_json')->from(Schema::USER_BOOKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->setMaxResults(5000);
		$result = $qb->executeQuery();
		$authors = [];
		foreach ($result->fetchAll() as $row) {
			foreach ($this->decodeJsonList($row['authors_json'] ?? null) as $author) {
				$authors[$author] = true;
			}
		}
		$result->closeCursor();
		$out = array_keys($authors);
		sort($out, SORT_NATURAL | SORT_FLAG_CASE);
		return $out;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalizeBook(array $row): array {
		return [
			'id' => (int)$row['id'],
			'libraryId' => (int)$row['library_id'],
			'fileId' => (int)$row['file_id'],
			'fileMetaId' => isset($row['file_meta_id']) ? (int)$row['file_meta_id'] : null,
			'title' => (string)$row['title'],
			'authors' => $this->decodeJsonList($row['authors_json'] ?? null),
			'format' => (string)$row['format'],
			'status' => (string)$row['status'],
			'rating' => isset($row['rating']) && $row['rating'] !== null ? (int)$row['rating'] : null,
			'hidden' => (int)($row['hidden'] ?? 0) === 1,
			'series' => isset($row['series']) && $row['series'] !== null && $row['series'] !== '' ? (string)$row['series'] : null,
			'seriesIndex' => isset($row['series_index']) && $row['series_index'] !== null && is_numeric($row['series_index']) ? (float)$row['series_index'] : null,
			'scanStatus' => (string)($row['scan_status'] ?? ''),
			'scanError' => $row['scan_error'] ?? null,
			'coverFileId' => isset($row['cover_file_id']) && $row['cover_file_id'] !== null ? (int)$row['cover_file_id'] : null,
			'etag' => $row['etag'] ?? null,
			'mime' => $row['mime'] ?? null,
			'size' => isset($row['size']) ? (int)$row['size'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'language' => isset($row['language']) && $row['language'] !== '' ? (string)$row['language'] : null,
			'publisher' => isset($row['publisher']) && $row['publisher'] !== '' ? (string)$row['publisher'] : null,
			'publishedAt' => isset($row['published_at']) && $row['published_at'] !== '' ? (string)$row['published_at'] : null,
			'description' => isset($row['description']) && $row['description'] !== '' ? (string)$row['description'] : null,
			'pageCount' => isset($row['page_count']) && $row['page_count'] !== null ? (int)$row['page_count'] : null,
			'identifiers' => $this->decodeIdentifiers($row['identifiers_json'] ?? null),
		];
	}

	/**
	 * @return list<array{type:string,value:string,verified:bool}>
	 */
	private function decodeIdentifiers(mixed $json): array {
		$decoded = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $item) {
			if (!is_array($item)) {
				continue;
			}
			$type = isset($item['type']) && is_string($item['type']) ? $item['type'] : 'id';
			$value = $item['normalizedValue'] ?? $item['rawValue'] ?? null;
			if (!is_string($value) || trim($value) === '') {
				continue;
			}
			$out[] = ['type' => $type, 'value' => trim($value), 'verified' => (bool)($item['verified'] ?? false)];
		}
		return array_slice($out, 0, 20);
	}

	/**
	 * Edit the user's metadata overlay (never the file itself).
	 *
	 * @param array{title?:mixed,authors?:mixed,status?:mixed} $fields
	 * @return array<string,mixed>
	 */
	public function updateBook(string $userId, int $bookId, array $fields): array {
		$this->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS);
		$changed = false;
		if (array_key_exists('title', $fields)) {
			$title = is_string($fields['title']) ? trim($fields['title']) : '';
			if ($title === '' || mb_strlen($title) > 512) {
				throw new ValidationException('Enter a title (up to 512 characters).', ['title' => 'invalid']);
			}
			$qb->set('title', $qb->createNamedParameter($title));
			$changed = true;
		}
		if (array_key_exists('authors', $fields)) {
			if (!is_array($fields['authors'])) {
				throw new ValidationException('Enter the authors as a list.', ['authors' => 'invalid']);
			}
			$authors = [];
			foreach ($fields['authors'] as $author) {
				if (!is_string($author)) {
					throw new ValidationException('Enter the authors as text.', ['authors' => 'invalid']);
				}
				$author = trim($author);
				if ($author !== '') {
					$authors[] = mb_substr($author, 0, 255);
				}
			}
			if (count($authors) > 100) {
				throw new ValidationException('Too many authors.', ['authors' => 'too_many']);
			}
			$qb->set('authors_json', $qb->createNamedParameter(json_encode($authors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
			$changed = true;
		}
		$syncProgressStatus = null;
		if (array_key_exists('status', $fields)) {
			$status = is_string($fields['status']) ? $fields['status'] : '';
			if (!ReadingStatus::isValid($status)) {
				throw new ValidationException('Choose a valid reading status.', ['status' => 'invalid']);
			}
			$qb->set('status', $qb->createNamedParameter($status));
			$syncProgressStatus = $status;
			$changed = true;
		}
		if (!$changed) {
			return $this->getBook($userId, $bookId);
		}
		$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
		if ($syncProgressStatus !== null) {
			// One status, two tables: a metadata edit must not leave the reader
			// (progress) on a different status than the library card.
			$progress = $this->db->getQueryBuilder();
			$progress->update(Schema::PROGRESS)
				->set('status', $progress->createNamedParameter($syncProgressStatus))
				->where($progress->expr()->eq('book_id', $progress->createNamedParameter($bookId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->andWhere($progress->expr()->eq('user_id', $progress->createNamedParameter($userId)));
			$progress->executeStatement();
		}
		return $this->getBook($userId, $bookId);
	}

	/**
	 * Remove a book from the user's BookCheck view. Files are never touched;
	 * a later scan of the same library re-adds it.
	 */
	public function hideBook(string $userId, int $bookId): void {
		$this->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('hidden', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/**
	 * Facet filters from the library panel: author, format, status.
	 *
	 * @param array{author?:mixed,format?:mixed,status?:mixed} $facets
	 */
	private function facetFilter(IQueryBuilder $qb, array $facets): void {
		$format = strtolower(trim(is_string($facets['format'] ?? null) ? $facets['format'] : ''));
		if ($format !== '') {
			$qb->andWhere($qb->expr()->eq($qb->func()->lower('b.format'), $qb->createNamedParameter($format)));
		}
		$status = is_string($facets['status'] ?? null) ? trim($facets['status']) : '';
		if ($status !== '' && ReadingStatus::isValid($status)) {
			$qb->andWhere($qb->expr()->eq('b.status', $qb->createNamedParameter($status)));
		}
		$series = is_string($facets['series'] ?? null) ? trim($facets['series']) : '';
		if ($series !== '') {
			$qb->andWhere($qb->expr()->eq('m.series', $qb->createNamedParameter($series)));
		}
		$author = is_string($facets['author'] ?? null) ? trim($facets['author']) : '';
		if ($author !== '') {
			$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($author)) . '%';
			$qb->andWhere($qb->expr()->like($qb->func()->lower('b.authors_json'), $qb->createNamedParameter($like)));
		}
	}

	/**
	 * Facet counts for the filter panel (bounded to the user's own rows).
	 *
	 * @return array{authors:list<array{value:string,count:int}>,formats:list<array{value:string,count:int}>,statuses:list<array{value:string,count:int}>}
	 */
	public function facets(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.format', 'b.status', 'b.authors_json', 'm.series')->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->setMaxResults(10000);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return FacetAggregator::aggregate($rows);
	}

	/**
	 * "Needs attention": metadata failed, or no author/title could be read.
	 */
	private function attentionFilter(IQueryBuilder $qb, bool $enabled): void {
		if (!$enabled) {
			return;
		}
		$qb->andWhere($qb->expr()->orX(
			$qb->expr()->isNull('m.scan_status'),
			$qb->expr()->neq('m.scan_status', $qb->createNamedParameter('ok')),
			$qb->expr()->isNull('b.authors_json'),
			$qb->expr()->in('b.authors_json', $qb->createNamedParameter(['', '[]'], IQueryBuilder::PARAM_STR_ARRAY)),
		));
	}

	/** Undo hideBook: the book reappears in the library. */
	public function restoreBook(string $userId, int $bookId): void {
		$this->getBook($userId, $bookId);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::USER_BOOKS)
			->set('hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	/** @return list<string> */
	private function decodeJsonList(mixed $json): array {
		if (!is_string($json) || $json === '') return [];
		$d = json_decode($json, true);
		if (!is_array($d)) return [];
		$out = [];
		foreach ($d as $v) { if (is_string($v) && $v !== '') $out[] = $v; }
		return $out;
	}
}
