<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-15 / AC-15-4: bounded SMTP retry policy.
 *
 * Transient failures retry at most three attempts (immediate, ~30 s, ~2 min).
 * Permanent failures (bad address, auth, missing provider, unsupported or
 * oversized attachment) fail once without retry.
 */
final class MailRetryPolicy
{
	public const MAX_ATTEMPTS = 3;
	/** Delay before the next attempt, keyed by attempts already made. */
	public const BACKOFF_SECONDS = [1 => 30, 2 => 120];

	/** Error codes that never retry. */
	public const PERMANENT = [
		'invalid_address',
		'no_provider',
		'no_recipient',
		'authentication_failed',
		'unsupported_format',
		'attachment_too_large',
		'source_unavailable',
	];

	/**
	 * @param int $attempts attempts already made (0 before the first try)
	 * @return array{retry:bool,delay:int,final:bool}
	 */
	public static function decide(int $attempts, string $errorCode): array
	{
		if (in_array($errorCode, self::PERMANENT, true)) {
			return ['retry' => false, 'delay' => 0, 'final' => true];
		}
		if ($attempts >= self::MAX_ATTEMPTS) {
			return ['retry' => false, 'delay' => 0, 'final' => true];
		}
		return ['retry' => true, 'delay' => self::BACKOFF_SECONDS[$attempts] ?? 120, 'final' => false];
	}
}
