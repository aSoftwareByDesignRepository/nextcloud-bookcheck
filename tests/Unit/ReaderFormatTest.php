<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReaderFormat;
use OCA\BookCheck\Util\ReadingStatus;
use PHPUnit\Framework\TestCase;

/**
 * Roster-equality guard: the reader dispatch in the web UI reads this exact
 * map from the boot state, so a format added here is never forgotten there.
 */
final class ReaderFormatTest extends TestCase
{
	public function testEverySupportedLibraryFormatHasAMode(): void
	{
		foreach (\OCA\BookCheck\Util\BookMetadataExtractor::SUPPORTED_FORMATS as $format) {
			$this->assertArrayHasKey($format, ReaderFormat::MODES, $format . ' has no reader mode');
		}
	}

	public function testModes(): void
	{
		$this->assertSame(ReaderFormat::REFLOWABLE, ReaderFormat::mode('EPUB'));
		$this->assertSame(ReaderFormat::REFLOWABLE, ReaderFormat::mode('fb2'));
		$this->assertSame(ReaderFormat::REFLOWABLE, ReaderFormat::mode('mobi'));
		$this->assertSame(ReaderFormat::REFLOWABLE, ReaderFormat::mode('azw'));
		$this->assertSame(ReaderFormat::PDF, ReaderFormat::mode('pdf'));
		$this->assertSame(ReaderFormat::COMIC, ReaderFormat::mode('cbz'));
		$this->assertSame(ReaderFormat::COMIC, ReaderFormat::mode('cbr'));
		$this->assertSame(ReaderFormat::COMIC, ReaderFormat::mode('cb7'));
		$this->assertSame(ReaderFormat::FALLBACK, ReaderFormat::mode('azw3'));
		$this->assertSame(ReaderFormat::FALLBACK, ReaderFormat::mode('djvu'));
		$this->assertSame(ReaderFormat::FALLBACK, ReaderFormat::mode('unknown'));
		$this->assertSame(ReaderFormat::FALLBACK, ReaderFormat::mode(''));
	}

	public function testReadingStatusRosterIsStable(): void
	{
		$this->assertSame(['unread', 'want_to_read', 'reading', 'rereading', 'on_hold', 'read', 'skimmed', 'abandoned'], ReadingStatus::ALL);
	}
}
