<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-14: pure Hardcover mapping rules.
 *
 * Matching order is fixed: cached previous match → saved provider id → ISBN-13
 * → ISBN-10 → title + first author. Only non-Unread statuses are eligible.
 */
final class HardcoverMapper
{
	public const MATCH_ORDER = ['cached', 'provider_id', 'isbn13', 'isbn10', 'title_author'];

	/** @var array<string,string> BookCheck canonical status → Hardcover status key */
	public const STATUS_TO_HARDCOVER = [
		'want_to_read' => 'want_to_read',
		'reading' => 'reading',
		'rereading' => 'reading',
		'on_hold' => 'paused',
		'read' => 'read',
		'skimmed' => 'read',
		'abandoned' => 'abandoned',
		'unread' => 'unread',
	];

	/** @var array<string,string> Hardcover status key → BookCheck canonical status */
	public const HARDCOVER_TO_STATUS = [
		'want_to_read' => 'want_to_read',
		'reading' => 'reading',
		'currently_reading' => 'reading',
		'paused' => 'on_hold',
		'read' => 'read',
		'finished' => 'read',
		'abandoned' => 'abandoned',
		'did_not_finish' => 'abandoned',
		'unread' => 'unread',
	];

	public static function normalizeToken(#[\SensitiveParameter] string $raw): string
	{
		$value = trim($raw);
		if (stripos($value, 'bearer ') === 0) {
			$value = trim(substr($value, 7));
		}
		return strcasecmp($value, 'bearer') === 0 ? '' : $value;
	}

	public static function isEligibleStatus(string $canonicalStatus): bool
	{
		return $canonicalStatus !== '' && $canonicalStatus !== 'unread';
	}

	public static function canonicalToHardcoverStatus(string $canonicalStatus): ?string
	{
		$mapped = self::STATUS_TO_HARDCOVER[strtolower($canonicalStatus)] ?? null;
		return $mapped === 'unread' ? null : $mapped;
	}

	public static function hardcoverToCanonicalStatus(string $hardcoverStatus): ?string
	{
		$key = strtolower(trim(str_replace([' ', '-'], '_', $hardcoverStatus)));
		return self::HARDCOVER_TO_STATUS[$key] ?? null;
	}

	/**
	 * Privacy is a 3-value enum; the numeric values are Hardcover's contract.
	 * Public = 1, followers = 2, private = 3 (documented assumption, real API
	 * verification is env_gap).
	 */
	public static function privacyValue(string $privacy): int
	{
		return match (strtolower($privacy)) {
			'public' => 1,
			'followers' => 2,
			default => 3,
		};
	}

	/** @param array<string,mixed> $identifiers */
	public static function isbn(array $identifiers, string $type): ?string
	{
		foreach ([$type, strtoupper($type)] as $key) {
			if (isset($identifiers[$key]) && is_scalar($identifiers[$key])) {
				$value = preg_replace('/[^0-9Xx]/', '', (string)$identifiers[$key]) ?? '';
				if ($type === 'isbn13' && strlen($value) === 13) {
					return $value;
				}
				if ($type === 'isbn10' && strlen($value) === 10) {
					return strtoupper($value);
				}
			}
		}
		return null;
	}

	/**
	 * Pick the next matching strategy given which evidence is available.
	 *
	 * @param array<string,bool> $available keyed by MATCH_ORDER entry
	 */
	public static function nextStrategy(array $available, array $tried = []): ?string
	{
		foreach (self::MATCH_ORDER as $strategy) {
			if (!empty($available[$strategy]) && !in_array($strategy, $tried, true)) {
				return $strategy;
			}
		}
		return null;
	}

	/**
	 * Build the Hardcover write payload. Progress is sent only when the
	 * matched edition has a page count; status/dates/rating/privacy always.
	 *
	 * @param array<string,mixed> $book BookCheck book
	 * @param array<string,mixed>|null $progress BookCheck progress
	 * @param array<string,mixed> $match hardcover match row
	 * @return array<string,mixed>
	 */
	public static function buildUpdateInput(array $book, ?array $progress, array $match, string $privacy): array
	{
		$status = self::canonicalToHardcoverStatus((string)($progress['status'] ?? $book['status'] ?? 'unread'));
		if ($status === null) {
			return [];
		}
		$input = [
			'hardcover_book_id' => $match['hardcover_book_id'] ?? null,
			'status' => $status,
			'privacy' => self::privacyValue($privacy),
		];
		if (!empty($progress['percent']) && !empty($match['page_count'])) {
			$input['progress_pages'] = max(0, min((int)$match['page_count'], (int)round(((float)$progress['percent'] / 100) * (int)$match['page_count'])));
		}
		if (!empty($progress['startedAt'])) {
			$input['started_at'] = gmdate('Y-m-d', (int)$progress['startedAt']);
		}
		if (!empty($progress['finishedAt'])) {
			$input['finished_at'] = gmdate('Y-m-d', (int)$progress['finishedAt']);
		}
		if (isset($book['rating']) && $book['rating'] !== null) {
			$input['rating'] = (float)$book['rating'];
		}
		return $input;
	}

	/**
	 * Pull preview classification. Never mutates; Ready is the only category a
	 * plain import applies, Review needs explicit selection, Conflicts are
	 * never overwritten and Unread local books are skipped.
	 *
	 * @param list<array<string,mixed>> $remote Hardcover library rows
	 * @param array<string,array<string,mixed>> $localByIsbn
	 * @param array<string,array<string,mixed>> $localByTitleAuthor
	 * @return array{ready:list<array<string,mixed>>,review:list<array<string,mixed>>,conflicts:list<array<string,mixed>>,unmatched:list<array<string,mixed>>,skipped:list<array<string,mixed>>}
	 */
	public static function classifyPull(array $remote, array $localByIsbn, array $localByTitleAuthor): array
	{
		$out = ['ready' => [], 'review' => [], 'conflicts' => [], 'unmatched' => [], 'skipped' => []];
		foreach ($remote as $item) {
			$remoteStatus = self::hardcoverToCanonicalStatus((string)($item['status'] ?? ''));
			$isbn = is_scalar($item['isbn13'] ?? null) ? preg_replace('/[^0-9]/', '', (string)$item['isbn13']) : '';
			$titleKey = mb_strtolower(trim((string)($item['title'] ?? ''))) . '|' . mb_strtolower(trim((string)($item['author'] ?? '')));
			$local = ($isbn !== '' ? ($localByIsbn[$isbn] ?? null) : null) ?? ($localByTitleAuthor[$titleKey] ?? null);
			$entry = [
				'hardcoverId' => $item['hardcoverId'] ?? null,
				'title' => $item['title'] ?? '',
				'isbn13' => $isbn !== '' ? $isbn : null,
				'remoteStatus' => $item['status'] ?? null,
				'remoteProgress' => $item['progressPages'] ?? null,
				'localBookId' => $local['id'] ?? null,
				'localStatus' => $local['status'] ?? null,
			];
			if ($remoteStatus === null || $remoteStatus === 'unread') {
				$out['skipped'][] = $entry;
			} elseif ($local === null) {
				$out['unmatched'][] = $entry;
			} elseif (($local['status'] ?? 'unread') !== 'unread' && $local['status'] !== $remoteStatus) {
				$out['conflicts'][] = $entry;
			} elseif (($local['status'] ?? 'unread') === 'unread') {
				$out['ready'][] = $entry;
			} else {
				$out['review'][] = $entry;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $response decoded GraphQL HTTP body
	 * @return array{data:array<string,mixed>,errors:list<string>}
	 */
	public static function parseGraphql(array $response): array
	{
		$data = is_array($response['data'] ?? null) ? $response['data'] : [];
		$errors = [];
		foreach ((array)($response['errors'] ?? []) as $error) {
			$errors[] = is_array($error) ? (string)($error['message'] ?? 'error') : (string)$error;
		}
		return ['data' => $data, 'errors' => $errors];
	}
}
