<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-12: pure mapping helpers for the Kobo sync protocol.
 *
 * Entitlement ids are opaque to the device and derived deterministically from
 * the owner-scoped book + file ids, so no extra mapping table is needed and a
 * device can never address another user's book: every id is resolved through
 * the authenticated user's own book index.
 */
final class KoboEntitlement
{
	/** Formats a Kobo device can receive from BookCheck. */
	public const DELIVERABLE_FORMATS = ['epub', 'kepub'];

	/** Kobo reading-state statuses that carry meaning for the canonical record. */
	public const KOBO_STATUS_MAP = [
		'ready' => 'unread',
		'readytoread' => 'unread',
		'reading' => 'reading',
		'finished' => 'read',
	];

	public static function idFor(int $bookId, int $fileId): string
	{
		$check = substr(hash('sha256', 'bookcheck-kobo:' . $bookId . ':' . $fileId), 0, 8);
		return 'bkc-' . $bookId . '-' . $fileId . '-' . $check;
	}

	/** @return array{bookId:int,fileId:int}|null */
	public static function parse(string $entitlementId): ?array
	{
		if (preg_match('/^bkc-(\d+)-(\d+)-([0-9a-f]{8})$/', $entitlementId, $m) !== 1) {
			return null;
		}
		$bookId = (int)$m[1];
		$fileId = (int)$m[2];
		if ($bookId < 1 || $fileId < 1) {
			return null;
		}
		// Recompute the check so a hand-crafted id is rejected.
		if (!hash_equals(self::idFor($bookId, $fileId), 'bkc-' . $bookId . '-' . $fileId . '-' . $m[3])) {
			return null;
		}
		return ['bookId' => $bookId, 'fileId' => $fileId];
	}

	public static function isDeliverable(string $format): bool
	{
		return in_array(strtolower($format), self::DELIVERABLE_FORMATS, true);
	}

	/** Kobo device status → canonical BookCheck reading status. */
	public static function canonicalStatus(string $koboStatus): string
	{
		$key = strtolower(str_replace(' ', '', $koboStatus));
		return self::KOBO_STATUS_MAP[$key] ?? 'unread';
	}

	/** Canonical BookCheck status → Kobo StatusInfo status. */
	public static function koboStatus(string $canonicalStatus): string
	{
		return match ($canonicalStatus) {
			'reading', 'rereading' => 'Reading',
			'read', 'skimmed' => 'Finished',
			'abandoned', 'on_hold' => 'ReadyToRead',
			default => 'ReadyToRead',
		};
	}

	/**
	 * Canonical locator → Kobo bookmark payload.
	 *
	 * @param array<string,mixed> $locator
	 * @return array{Location:array{Value:string,Type:string},ProgressPercent:float,ContentSourceProgressPercent:float}
	 */
	public static function bookmarkFromLocator(array $locator, ?float $percent): array
	{
		$value = '';
		if (isset($locator['fragment']) && is_string($locator['fragment']) && $locator['fragment'] !== '') {
			$value = $locator['fragment'];
		} elseif (isset($locator['cfi']) && is_string($locator['cfi']) && $locator['cfi'] !== '') {
			$value = $locator['cfi'];
		} elseif (isset($locator['href']) && is_string($locator['href']) && $locator['href'] !== '') {
			$value = $locator['href'];
		} elseif (isset($locator['page']) && $locator['page'] !== null) {
			$value = 'page.' . (int)$locator['page'];
		} elseif (isset($locator['progression']) && $locator['progression'] !== null) {
			$value = sprintf('progression.%.6f', (float)$locator['progression']);
		}
		$pct = $percent !== null ? max(0.0, min(100.0, $percent)) : 0.0;
		return [
			'Location' => ['Value' => $value !== '' ? $value : 'progression.0.000000', 'Type' => 'KoboSpan'],
			'ProgressPercent' => $pct,
			'ContentSourceProgressPercent' => $pct,
		];
	}

	/**
	 * Kobo bookmark → canonical locator (never trusts the device for fileId).
	 *
	 * @param array<string,mixed> $bookmark
	 * @return array<string,mixed>
	 */
	public static function locatorFromBookmark(array $bookmark, int $fileId, ?string $deviceId = null, ?int $timestamp = null): array
	{
		$location = is_array($bookmark['Location'] ?? null) ? $bookmark['Location'] : [];
		$value = is_scalar($location['Value'] ?? null) ? (string)$location['Value'] : '';
		$type = is_scalar($location['Type'] ?? null) ? (string)$location['Type'] : 'KoboSpan';
		$percent = $bookmark['ProgressPercent'] ?? $bookmark['ContentSourceProgressPercent'] ?? null;
		$progression = is_numeric($percent) ? max(0.0, min(1.0, ((float)$percent) / 100)) : null;
		$locator = [
			'kind' => 'kobo',
			'fileId' => $fileId,
			'fragment' => $value !== '' ? $value : null,
			'progression' => $progression,
			'deviceId' => $deviceId,
			'clientTimestamp' => $timestamp,
		];
		if ($type !== 'KoboSpan' && $value !== '') {
			$locator['cfi'] = $value;
			unset($locator['fragment']);
		}
		return $locator;
	}

	/**
	 * Static hyphenation toggle stays a converter setting; the converter
	 * version is part of every cache key so stale KEPUBs are never served.
	 */
	public static function kepubCacheKey(int $fileId, string $etag, bool $hyphenation): string
	{
		return hash('sha256', $fileId . ':' . $etag . ':' . ($hyphenation ? 'hyph' : 'plain') . ':' . \OCA\BookCheck\Service\KepubConverter::VERSION);
	}
}
