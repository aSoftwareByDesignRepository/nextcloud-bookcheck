<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-07: opaque, versioned sync cursor.
 *
 * The cursor is `{t, u, p, a, c}`: a watermark timestamp plus the last row id
 * already returned per entity at that timestamp (user_books, progress,
 * annotations, collections). A delta query is
 * `updated_at > t OR (updated_at = t AND id > entityId)`, so a client can
 * never skip a row written in the same second as the watermark.
 *
 * Decoding is tolerant by design: a malformed/foreign cursor restarts from the
 * beginning (the delta endpoint is at-least-once and clients dedupe by id),
 * it never throws.
 */
final class SyncCursor
{
	public const ENTITIES = ['u', 'p', 'a', 'c'];

	/**
	 * @return array{t:int,u:int,p:int,a:int,c:int}
	 */
	public static function decode(?string $raw): array
	{
		$out = ['t' => 0, 'u' => 0, 'p' => 0, 'a' => 0, 'c' => 0];
		if ($raw === null || $raw === '') {
			return $out;
		}
		$padded = strtr($raw, '-_', '+/');
		$padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
		$json = base64_decode($padded, true);
		if ($json === false) {
			return $out;
		}
		$data = json_decode($json, true);
		if (!is_array($data)) {
			return $out;
		}
		$out['t'] = max(0, (int)($data['t'] ?? 0));
		foreach (self::ENTITIES as $entity) {
			$out[$entity] = max(0, (int)($data[$entity] ?? 0));
		}
		return $out;
	}

	/**
	 * @param array{t:int,u:int,p:int,a:int,c:int} $cursor
	 */
	public static function encode(array $cursor): string
	{
		$payload = ['t' => max(0, (int)($cursor['t'] ?? 0))];
		foreach (self::ENTITIES as $entity) {
			$payload[$entity] = max(0, (int)($cursor[$entity] ?? 0));
		}
		return rtrim(strtr(base64_encode((string)json_encode($payload)), '+/', '-_'), '=');
	}

	/**
	 * Advance the cursor without ever skipping a row.
	 *
	 * @param array{t:int,u:int,p:int,a:int,c:int} $cursor
	 * @param array<string,array{updatedAt:int,lastId:int}|null> $maxima per entity:
	 *        the highest updated_at returned in this page and the highest row id
	 *        among rows at exactly that updated_at (null when nothing returned)
	 * @return array{t:int,u:int,p:int,a:int,c:int}
	 */
	public static function advance(array $cursor, array $maxima): array
	{
		$min = null;
		foreach (self::ENTITIES as $entity) {
			$entry = $maxima[$entity] ?? null;
			if ($entry === null || $entry['updatedAt'] <= 0) {
				continue;
			}
			$min = $min === null ? $entry['updatedAt'] : min($min, $entry['updatedAt']);
		}
		if ($min === null) {
			return $cursor;
		}
		$next = ['t' => $min];
		foreach (self::ENTITIES as $entity) {
			$entry = $maxima[$entity] ?? null;
			if ($entry === null || $entry['updatedAt'] <= 0) {
				$next[$entity] = $cursor[$entity];
				continue;
			}
			if ($entry['updatedAt'] === $min) {
				$next[$entity] = max($cursor[$entity] ?? 0, $entry['lastId']);
			} else {
				// This entity is ahead of the watermark; it will be re-read next
				// page (at-least-once). Reset its id so nothing at `min` is lost.
				$next[$entity] = 0;
			}
		}
		return $next;
	}
}
