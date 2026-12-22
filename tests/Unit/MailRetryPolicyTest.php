<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\MailRetryPolicy;
use PHPUnit\Framework\TestCase;

/** FM-15 / AC-15-4: bounded retries, permanent failures fail fast. */
final class MailRetryPolicyTest extends TestCase
{
	public function testTransientFailuresBackOffThreeTimes(): void
	{
		self::assertSame(['retry' => true, 'delay' => 30, 'final' => false], MailRetryPolicy::decide(1, 'smtp_error'));
		self::assertSame(['retry' => true, 'delay' => 120, 'final' => false], MailRetryPolicy::decide(2, 'smtp_error'));
		self::assertSame(['retry' => false, 'delay' => 0, 'final' => true], MailRetryPolicy::decide(3, 'smtp_error'));
	}

	public function testPermanentFailuresNeverRetry(): void
	{
		foreach (MailRetryPolicy::PERMANENT as $code) {
			self::assertSame(['retry' => false, 'delay' => 0, 'final' => true], MailRetryPolicy::decide(0, $code), $code);
		}
	}
}
