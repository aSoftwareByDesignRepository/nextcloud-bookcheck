<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-08: validation of one client-sync annotation item.
 *
 * The uuid is the idempotency identity (a retried offline event carries the
 * same uuid), so it is validated before any DB access and never generated
 * server-side for a sync item.
 */
final class AnnotationSyncItem
{
	public const MAX_ITEMS = 100;
	public const UPSERT = 'upsert';
	public const DELETE = 'delete';

	/** @param array<string,mixed> $item */
	public static function uuid(array $item): ?string
	{
		$uuid = isset($item['uuid']) && is_string($item['uuid']) ? trim($item['uuid']) : '';
		if ($uuid === '' || strlen($uuid) > 64 || preg_match('/^[A-Za-z0-9._:-]+$/', $uuid) !== 1) {
			return null;
		}
		return $uuid;
	}

	/** @param array<string,mixed> $item */
	public static function op(array $item): string
	{
		return (isset($item['op']) && $item['op'] === self::DELETE) ? self::DELETE : self::UPSERT;
	}

	/**
	 * Optional client base revision for optimistic concurrency. Absent means
	 * "blind write" (the client accepts the server's latest state).
	 *
	 * @param array<string,mixed> $item
	 */
	public static function baseUpdatedAt(array $item): ?int
	{
		if (!isset($item['baseUpdatedAt']) || !is_numeric($item['baseUpdatedAt'])) {
			return null;
		}
		return max(0, (int)$item['baseUpdatedAt']);
	}
}
