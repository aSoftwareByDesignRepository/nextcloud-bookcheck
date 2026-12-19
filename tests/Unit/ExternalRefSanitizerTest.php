<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ExternalRefSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * FM-28 / AC-28-3: external reference validation.
 */
final class ExternalRefSanitizerTest extends TestCase
{
	private ExternalRefSanitizer $s;

	protected function setUp(): void
	{
		$this->s = new ExternalRefSanitizer();
	}

	public function testValidSnapshot(): void
	{
		$clean = $this->s->clean('MemoCheck', ' page:42 ', ' Meeting notes ', 'https://cloud.example.com/apps/memocheck/page/42');
		self::assertSame('memocheck', $clean['sourceApp']);
		self::assertSame('page:42', $clean['sourceRef']);
		self::assertSame('Meeting notes', $clean['displayLabel']);
		self::assertSame('https://cloud.example.com/apps/memocheck/page/42', $clean['urlSnapshot']);
	}

	public function testUnknownSiblingRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->s->clean('evilapp', 'ref', 'label', null);
	}

	public function testEmptyRefAndLabelRejected(): void
	{
		foreach ([['', 'label'], ['ref', '']] as [$ref, $label]) {
			try {
				$this->s->clean('memocheck', $ref, $label, null);
				self::fail('should reject');
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testJavascriptAndDataUrlsRejected(): void
	{
		foreach (['javascript:alert(1)', 'data:text/html,<script>', '//no-scheme.example/x', 'ftp://x/y', 'https://user:pass@host/x'] as $url) {
			try {
				$this->s->url($url);
				self::fail('should reject ' . $url);
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testControlCharsAndLengthCaps(): void
	{
		$clean = $this->s->clean('ticketcheck', "ref\r\ninjected", str_repeat('x', 400), null);
		self::assertSame('ref injected', $clean['sourceRef']);
		self::assertSame(ExternalRefSanitizer::MAX_LABEL, mb_strlen($clean['displayLabel']));
		self::assertNull($clean['urlSnapshot']);
	}

	public function testHttpAllowedForLocalDevButNotMissingHost(): void
	{
		self::assertSame('http://localhost:8081/apps/memocheck/', $this->s->url('http://localhost:8081/apps/memocheck/'));
		$this->expectException(\InvalidArgumentException::class);
		$this->s->url('/relative/path');
	}
}
