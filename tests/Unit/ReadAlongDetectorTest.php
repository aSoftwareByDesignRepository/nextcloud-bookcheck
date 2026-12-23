<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReadAlongDetector;
use PHPUnit\Framework\TestCase;

final class ReadAlongDetectorTest extends TestCase
{
	public function testSmilAndAudioMarkAReadAlong(): void
	{
		self::assertTrue(ReadAlongDetector::isReadAlong(['META-INF/container.xml', 'OEBPS/content.opf', 'OEBPS/ch1.smil', 'OEBPS/ch1.mp3']));
		self::assertTrue(ReadAlongDetector::isReadAlong(['a.SMIL', 'a.M4A']));
	}

	public function testOrdinaryEpubWithAudioIsNotFlagged(): void
	{
		self::assertFalse(ReadAlongDetector::isReadAlong(['OEBPS/content.opf', 'OEBPS/ch1.xhtml', 'OEBPS/bonus.mp3']));
	}

	public function testSmilWithoutAudioIsNotFlagged(): void
	{
		self::assertFalse(ReadAlongDetector::isReadAlong(['OEBPS/ch1.smil', 'OEBPS/ch1.xhtml']));
	}

	public function testEmptyArchive(): void
	{
		self::assertFalse(ReadAlongDetector::isReadAlong([]));
	}

	public function testAudioEntries(): void
	{
		self::assertTrue(ReadAlongDetector::isAudioEntry('OEBPS/ch1.mp3'));
		self::assertTrue(ReadAlongDetector::isAudioEntry('OEBPS/ch1.smil'));
		self::assertFalse(ReadAlongDetector::isAudioEntry('OEBPS/ch1.xhtml'));
	}
}
