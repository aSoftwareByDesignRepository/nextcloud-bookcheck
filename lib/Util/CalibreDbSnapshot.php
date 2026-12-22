<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-03 / AC-03-8/9 / NFR-35 / NN-16: bounded READ-ONLY snapshot of a Calibre
 * `metadata.db`.
 *
 * The Calibre library is never opened directly: its bytes are copied to a
 * 0600 temp snapshot which is opened read-only, queried with limits, and
 * deleted afterwards (the original is never written, locked or vacuumed).
 * Returns null with a reason when SQLite is unavailable, the DB is too large
 * or the snapshot cannot be opened, so the caller falls back to OPF sidecars.
 */
final class CalibreDbSnapshot
{
	public const MAX_DB_BYTES = 256 * 1024 * 1024;
	public const MAX_BOOKS = 5000;
	public const BUSY_TIMEOUT_MS = 5000;

	private ?string $reason = null;
	private ?string $snapshotPath = null;

	public function sqliteAvailable(): bool
	{
		return class_exists(\SQLite3::class);
	}

	public function lastReason(): ?string
	{
		return $this->reason;
	}

	/**
	 * Open a read-only snapshot. Caller must call close() in finally.
	 */
	public function open(string $sourcePath, int $maxBytes = self::MAX_DB_BYTES): ?\SQLite3
	{
		$this->reason = null;
		$this->snapshotPath = null;
		if (!$this->sqliteAvailable()) {
			$this->reason = 'sqlite_unavailable';
			return null;
		}
		if (!is_file($sourcePath) || !is_readable($sourcePath)) {
			$this->reason = 'source_missing';
			return null;
		}
		$size = (int)filesize($sourcePath);
		if ($size < 1 || $size > $maxBytes) {
			$this->reason = 'db_too_large';
			return null;
		}

		$tmp = tempnam(sys_get_temp_dir(), 'bkc-calibre-');
		if ($tmp === false) {
			$this->reason = 'snapshot_unavailable';
			return null;
		}
		@chmod($tmp, 0600);
		try {
			$in = fopen($sourcePath, 'rb');
			$out = fopen($tmp, 'wb');
			if ($in === false || $out === false) {
				throw new \RuntimeException('snapshot_copy_failed');
			}
			try {
				$copied = stream_copy_to_stream($in, $out, $maxBytes + 1);
			} finally {
				fclose($in);
				fclose($out);
			}
			if ($copied === false || $copied > $maxBytes) {
				throw new \RuntimeException('db_too_large');
			}
			// Read-only open: the snapshot is a query-only copy.
			$db = new \SQLite3($tmp, SQLITE3_OPEN_READONLY);
			$db->busyTimeout(self::BUSY_TIMEOUT_MS);
			$this->snapshotPath = $tmp;
			return $db;
		} catch (\Throwable $e) {
			@unlink($tmp);
			$this->reason = $e->getMessage() === 'db_too_large' ? 'db_too_large' : 'snapshot_invalid';
			return null;
		}
	}

	public function close(?\SQLite3 $db): void
	{
		if ($db !== null) {
			try {
				$db->close();
			} catch (\Throwable) {
			}
		}
		if ($this->snapshotPath !== null) {
			@unlink($this->snapshotPath);
			$this->snapshotPath = null;
		}
	}

	/**
	 * @return list<array{
	 *   calibreId:int,title:string,titleSort:?string,authors:list<string>,series:?string,
	 *   seriesIndex:?float,tags:list<string>,publisher:?string,pubdate:?string,
	 *   languages:list<string>,rating:?int,description:?string,uuid:?string,
	 *   relativePath:?string,identifiers:list<array{type:string,value:string,provenance:string}>
	 * }>
	 */
	public function readBooks(\SQLite3 $db, int $limit = self::MAX_BOOKS): array
	{
		$limit = max(1, min(self::MAX_BOOKS, $limit));
		$sql = 'SELECT b.id, b.title, b.sort, b.pubdate, b.path, b.uuid, b.series_index,
			(SELECT group_concat(a.name, \'|\') FROM authors a JOIN books_authors_link l ON l.author = a.id WHERE l.book = b.id) AS authors,
			s.name AS series,
			(SELECT group_concat(t.name, \'|\') FROM tags t JOIN books_tags_link tl ON tl.tag = t.id WHERE tl.book = b.id) AS tags,
			p.name AS publisher,
			(SELECT group_concat(lg.lang_code, \'|\') FROM languages lg JOIN books_languages_link ll ON ll.lang_code = lg.id WHERE ll.book = b.id) AS languages,
			c.text AS comments,
			(SELECT rt.rating FROM ratings rt JOIN books_ratings_link rl ON rl.rating = rt.id WHERE rl.book = b.id LIMIT 1) AS rating
			FROM books b
			LEFT JOIN books_series_link sl ON sl.book = b.id
			LEFT JOIN series s ON s.id = sl.series
			LEFT JOIN publishers p ON p.id = b.publisher
			LEFT JOIN comments c ON c.book = b.id
			ORDER BY b.id ASC
			LIMIT ' . $limit;
		$result = $db->query($sql);
		if (!$result instanceof \SQLite3Result) {
			throw new \RuntimeException('calibre_db_query_failed');
		}
		$books = [];
		while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
			$calibreId = (int)$row['id'];
			$books[$calibreId] = [
				'calibreId' => $calibreId,
				'title' => $this->clean((string)($row['title'] ?? '')),
				'titleSort' => $this->nullable($row['sort'] ?? null),
				'authors' => $this->split((string)($row['authors'] ?? '')),
				'series' => $this->nullable($row['series'] ?? null),
				'seriesIndex' => is_numeric($row['series_index'] ?? null) ? (float)$row['series_index'] : null,
				'tags' => $this->split((string)($row['tags'] ?? '')),
				'publisher' => $this->nullable($row['publisher'] ?? null),
				'pubdate' => $this->nullable($row['pubdate'] ?? null),
				'languages' => $this->split((string)($row['languages'] ?? '')),
				'rating' => isset($row['rating']) && (int)$row['rating'] > 0 ? max(1, min(5, (int)round((int)$row['rating'] / 2))) : null,
				'description' => isset($row['comments']) ? $this->plainText((string)$row['comments']) : null,
				'uuid' => $this->nullable($row['uuid'] ?? null),
				'relativePath' => $this->nullable($row['path'] ?? null),
				'identifiers' => [],
			];
		}
		$result->finalize();

		// Identifiers (isbn/asin/amazon/google/goodreads/...).
		$idResult = $db->query('SELECT book, type, val FROM identifiers ORDER BY book ASC LIMIT ' . (self::MAX_BOOKS * 4));
		if ($idResult instanceof \SQLite3Result) {
			while ($idRow = $idResult->fetchArray(SQLITE3_ASSOC)) {
				$bookId = (int)$idRow['book'];
				if (!isset($books[$bookId])) {
					continue;
				}
				$type = strtolower(trim((string)$idRow['type']));
				$value = trim((string)$idRow['val']);
				if ($value === '') {
					continue;
				}
				$normalizedType = match ($type) {
					'isbn' => 'isbn',
					'asin', 'amazon' => 'asin',
					default => $type !== '' ? $type : 'provider',
				};
				$books[$bookId]['identifiers'][] = ['type' => $normalizedType, 'value' => $value, 'provenance' => 'calibre-db'];
			}
			$idResult->finalize();
		}

		return array_values($books);
	}

	/**
	 * Custom columns are never guessed into first-class fields: this returns
	 * the declared columns and their simple values so the caller can apply an
	 * explicit mapping (text/series only) and report the rest as skipped.
	 *
	 * @return array{
	 *   columns:list<array{id:int,label:string,name:string,datatype:string}>,
	 *   values:array<int,array<string,mixed>>
	 * }
	 */
	public function readCustomColumns(\SQLite3 $db): array
	{
		$columns = [];
		$result = $db->query('SELECT id, label, name, datatype FROM custom_columns ORDER BY id ASC LIMIT 200');
		if ($result instanceof \SQLite3Result) {
			while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
				$columns[] = [
					'id' => (int)$row['id'],
					'label' => (string)($row['label'] ?? ''),
					'name' => (string)($row['name'] ?? ''),
					'datatype' => strtolower((string)($row['datatype'] ?? '')),
				];
			}
			$result->finalize();
		}
		$values = [];
		foreach ($columns as $column) {
			if (!in_array($column['datatype'], ['text', 'series'], true)) {
				continue;
			}
			$table = 'custom_column_' . $column['id'];
			if ($column['datatype'] === 'series') {
				$sql = 'SELECT cc.book, s.name AS value FROM ' . $table . ' cc LEFT JOIN series s ON s.id = cc.value LIMIT ' . self::MAX_BOOKS;
			} else {
				$sql = 'SELECT book, value FROM ' . $table . ' LIMIT ' . self::MAX_BOOKS;
			}
			$rows = $db->query($sql);
			if (!$rows instanceof \SQLite3Result) {
				continue;
			}
			while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
				$bookId = (int)$row['book'];
				$value = $row['value'] ?? null;
				if (is_string($value) && trim($value) !== '') {
					$values[$bookId][$column['label']] = trim($value);
				}
			}
			$rows->finalize();
		}
		return ['columns' => $columns, 'values' => $values];
	}

	/** @return list<string> */
	private function split(string $value): array
	{
		$out = [];
		foreach (explode('|', $value) as $part) {
			$part = $this->clean($part);
			if ($part !== '' && !in_array($part, $out, true)) {
				$out[] = $part;
			}
		}
		return $out;
	}

	private function nullable(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		$value = $this->clean((string)$value);
		return $value !== '' ? $value : null;
	}

	private function clean(string $value): string
	{
		$value = str_replace(["\r", "\n", "\t", "\0"], ' ', $value);
		$value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
		return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
	}

	private function plainText(string $value): string
	{
		$text = preg_replace('/<br\s*\/?>/i', "\n", $value) ?? $value;
		$text = preg_replace('/<\/p>/i', "\n\n", $text) ?? $text;
		return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
}
