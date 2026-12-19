<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ExportSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * INV-5 / SEC-31 / AC-08-5: export and header injection safety.
 */
final class ExportSanitizerTest extends TestCase
{
	private ExportSanitizer $s;

	protected function setUp(): void
	{
		$this->s = new ExportSanitizer();
	}

	public function testCsvFormulaCellsAreNeutralized(): void
	{
		foreach (['=HYPERLINK("http://evil")', '+1+1', '-2+3', '@SUM(A1)', "\tcmd", "\rcmd", "\x0Bcmd"] as $payload) {
			$cell = $this->s->csvCell($payload);
			$parsed = str_getcsv($cell);
			$value = $parsed[0] ?? '';
			self::assertStringStartsWith("'", $value, 'payload: ' . $payload);
		}
	}

	public function testCsvNormalTextUntouched(): void
	{
		self::assertSame('hello world', $this->s->csvCell('hello world'));
	}

	public function testCsvQuotesCommasQuotesAndNewlines(): void
	{
		self::assertSame('"a,b"', $this->s->csvCell('a,b'));
		self::assertSame('"say ""hi"""', $this->s->csvCell('say "hi"'));
		self::assertSame("\"line1\nline2\"", $this->s->csvCell("line1\nline2"));
	}

	public function testNulIsStripped(): void
	{
		self::assertSame('ab', $this->s->csvCell("a\0b"));
	}

	public function testCsvRow(): void
	{
		self::assertSame("a,'=1,2\r\n", $this->s->csvRow(['a', '=1', 2]));
	}

	public function testContentDispositionIsRfc5987AndInjectionSafe(): void
	{
		$header = $this->s->contentDisposition("evil\r\nX-Injected: yes\";.epub");
		self::assertStringNotContainsString("\r", $header);
		self::assertStringNotContainsString("\n", $header);
		self::assertStringContainsString("filename*=UTF-8''", $header);
		self::assertStringStartsWith('attachment;', $header);
	}

	public function testContentDispositionUnicode(): void
	{
		$header = $this->s->contentDisposition('Bücher.epub');
		self::assertStringContainsString(rawurlencode('Bücher.epub'), $header);
	}

	public function testZipEntryNamesAreTraversalFree(): void
	{
		self::assertSame('a/b.txt', $this->s->zipEntryName('../../a/./b.txt'));
		self::assertSame('a/b.txt', $this->s->zipEntryName('/a\\b.txt'));
		self::assertSame('a_b', $this->s->zipEntryName('a?b'));
	}

	public function testMarkdownTextStripsControlCharsAndFrontMatter(): void
	{
		self::assertSame('abc', $this->s->markdownText("a\x00b\x01c"));
		self::assertStringStartsWith('\\---', $this->s->markdownText("---\ntitle: hijack\n---"));
	}
}
