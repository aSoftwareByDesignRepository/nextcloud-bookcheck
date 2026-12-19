<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\PalmDoc;
use PHPUnit\Framework\TestCase;

final class PalmDocTest extends TestCase
{
	public function testPlainAsciiPassesThrough(): void
	{
		$this->assertSame('Hello world', PalmDoc::decompress('Hello world'));
	}

	public function testNullAndSpaceCompressionOpcodes(): void
	{
		// 0x00 -> NUL, 0xC0|'A' -> space + 'A'
		$this->assertSame("\0 A", PalmDoc::decompress("\x00\xc1"));
	}

	public function testLiteralRunOpcode(): void
	{
		// 0x03 -> copy the next three bytes literally.
		$this->assertSame("\x80\x81\x82", PalmDoc::decompress("\x03\x80\x81\x82"));
	}

	public function testLz77CopyWithOverlap(): void
	{
		// "abc" + (distance 3, length 6) -> "abcabcabc"
		$pair = (3 << 3) | (6 - 3);
		$encoded = 'abc' . chr(0x80 | ($pair >> 8)) . chr($pair & 0xff);
		$this->assertSame('abcabcabc', PalmDoc::decompress($encoded));
	}

	public function testTrimsToExpectedLength(): void
	{
		$this->assertSame('abc', PalmDoc::decompress('abcdef', 3));
	}

	public function testInvalidDistanceStopsWithoutError(): void
	{
		// Copy from 100 bytes back when nothing has been emitted yet.
		$pair = (100 << 3) | 0;
		$encoded = chr(0x80 | ($pair >> 8)) . chr($pair & 0xff);
		$this->assertSame('', PalmDoc::decompress($encoded));
	}

	public function testIncompleteOpcodeAtEndIsIgnored(): void
	{
		$this->assertSame('a', PalmDoc::decompress('a' . "\x80"));
	}

	public function testOverlapCopyFromOneByteSource(): void
	{
		// "a" + (distance 1, length 10) -> eleven a's.
		$pair = (1 << 3) | (10 - 3);
		$encoded = 'a' . chr(0x80 | ($pair >> 8)) . chr($pair & 0xff);
		$this->assertSame(str_repeat('a', 11), PalmDoc::decompress($encoded));
	}
}
