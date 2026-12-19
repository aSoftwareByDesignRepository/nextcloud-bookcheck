<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\MobiDocument;
use PHPUnit\Framework\TestCase;

final class MobiDocumentTest extends TestCase
{
	private function fixture(): string
	{
		$bytes = file_get_contents(__DIR__ . '/../fixtures/sample.mobi');
		$this->assertIsString($bytes);
		return $bytes;
	}

	/** Byte offset of text record 0 in the PalmDB container. */
	private function record0Offset(string $bytes): int
	{
		return unpack('N', substr($bytes, 78, 4))[1] ?? 0;
	}

	public function testReadsTitleTocAndChapterText(): void
	{
		$doc = MobiDocument::open($this->fixture());
		$this->assertSame('BookCheck Reader Fixture', $doc->title());
		$toc = $doc->toc();
		$this->assertNotEmpty($toc);
		$this->assertSame('First Chapter', $toc[0]['label']);
		$this->assertSame('Second Chapter', $toc[1]['label']);
		$chapter = $doc->chapter($toc[0]['href']);
		$this->assertStringContainsString('lantern of the archive', $chapter['html']);
		$this->assertNull($chapter['prevHref']);
	}

	public function testDrmEncryptedFileIsRefused(): void
	{
		$bytes = $this->fixture();
		$offset = $this->record0Offset($bytes);
		// PalmDOC header: encryption flag at offset 12 (big endian).
		$bytes[$offset + 12] = "\x00";
		$bytes[$offset + 13] = "\x02";
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('drm');
		MobiDocument::open($bytes);
	}

	public function testKf8OnlyFileIsRefused(): void
	{
		$bytes = $this->fixture();
		$offset = $this->record0Offset($bytes);
		// MOBI header file version at 16 + 20.
		$bytes[$offset + 36] = "\x00";
		$bytes[$offset + 37] = "\x00";
		$bytes[$offset + 38] = "\x00";
		$bytes[$offset + 39] = "\x08";
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('kf8_unsupported');
		MobiDocument::open($bytes);
	}

	public function testCorruptAndForeignFilesAreRejected(): void
	{
		foreach (["", "short", str_repeat('x', 200)] as $bad) {
			try {
				MobiDocument::open($bad);
				$this->fail('expected a rejection');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('not_mobi', $e->getMessage());
			}
		}
	}

	public function testUnknownChapterHrefIsRejected(): void
	{
		$doc = MobiDocument::open($this->fixture());
		$this->expectException(\InvalidArgumentException::class);
		$doc->chapter('part-999.xhtml');
	}
}
