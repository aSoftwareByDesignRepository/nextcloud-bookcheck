<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * Canonical reading-status roster. Server validators and the UI vocabulary
 * derive from this one list (roster-equality contract).
 */
final class ReadingStatus {
	public const UNREAD = 'unread';
	public const WANT_TO_READ = 'want_to_read';
	public const READING = 'reading';
	public const REREADING = 'rereading';
	public const ON_HOLD = 'on_hold';
	public const READ = 'read';
	public const SKIMMED = 'skimmed';
	public const ABANDONED = 'abandoned';

	public const ALL = [
		self::UNREAD, self::WANT_TO_READ, self::READING, self::REREADING,
		self::ON_HOLD, self::READ, self::SKIMMED, self::ABANDONED,
	];

	public static function isValid(string $status): bool {
		return in_array($status, self::ALL, true);
	}
}
