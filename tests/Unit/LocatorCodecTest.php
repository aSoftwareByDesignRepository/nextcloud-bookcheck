<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\LocatorCodec;
use PHPUnit\Framework\TestCase;

/**
 * FM-07: canonical locator v1 contract.
 */
final class LocatorCodecTest extends TestCase
{
	private LocatorCodec $c;

	protected function setUp(): void
	{
		$this->c = new LocatorCodec();
	}

	public function testNormalizesFullLocator(): void
	{
		$locator = $this->c->normalize([
			'kind' => 'epub',
			'fileId' => 42,
			'format' => 'epub',
			'href' => 'chapter3.xhtml',
			'cfi' => 'epubcfi(/6/8!/4/2/2)',
			'progression' => 1.7,
			'page' => -3,
			'deviceId' => 'device-1',
			'clientTimestamp' => 1700000000,
		]);
		self::assertSame(1, $locator['v']);
		self::assertSame('epub', $locator['kind']);
		self::assertSame(42, $locator['fileId']);
		self::assertSame('chapter3.xhtml', $locator['href']);
		self::assertSame(1.0, $locator['progression'], 'progression is clamped to 1');
		self::assertSame(0, $locator['page'], 'page is never negative');
		self::assertSame(1700000000, $locator['clientTimestamp']);
	}

	public function testUnknownKeysAreDropped(): void
	{
		$locator = $this->c->normalize(['cfi' => 'x', 'isAdmin' => true, 'userId' => 'someone']);
		self::assertArrayNotHasKey('isAdmin', $locator);
		self::assertArrayNotHasKey('userId', $locator);
	}

	public function testUnknownKindFallsBackToGeneric(): void
	{
		self::assertSame('generic', $this->c->normalize(['kind' => 'hax', 'page' => 1])['kind']);
	}

	public function testRejectsLocatorWithoutPosition(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->c->normalize(['kind' => 'epub', 'deviceId' => 'd']);
	}

	public function testCapsLongStrings(): void
	{
		$locator = $this->c->normalize(['cfi' => str_repeat('a', 10000)]);
		self::assertSame(4096, mb_strlen((string)$locator['cfi']));
	}

	public function testInvalidFileIdBecomesNull(): void
	{
		self::assertNull($this->c->normalize(['page' => 1, 'fileId' => -5])['fileId']);
	}
}
