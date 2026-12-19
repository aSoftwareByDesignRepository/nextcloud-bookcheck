<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\AnnotationExporter;
use OCA\BookCheck\Util\ExportSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * FM-08 / INV-5 / SEC-31: annotation export safety.
 */
final class AnnotationExporterTest extends TestCase
{
	private AnnotationExporter $e;

	protected function setUp(): void
	{
		$this->e = new AnnotationExporter(new ExportSanitizer());
	}

	private function annotations(): array
	{
		return [[
			'id' => 7,
			'bookId' => 3,
			'kind' => 'highlight',
			'color' => 'yellow',
			'locator' => ['kind' => 'epub', 'cfi' => 'epubcfi(/6/4)'],
			'quote' => '=HYPERLINK("http://evil") <script>alert(1)</script>',
			'note' => "line1\nline2",
			'source' => 'web',
			'createdAt' => 100,
			'updatedAt' => 200,
		]];
	}

	public function testMarkdownHasNoRawScriptAndNeutralizesFrontMatter(): void
	{
		$export = $this->e->markdown("---\ntitle: hijack\n---", $this->annotations());
		self::assertStringNotContainsString('<script>', $export['body']);
		self::assertStringContainsString('&lt;script&gt;', $export['body']);
		self::assertStringContainsString('\\---', $export['body']);
		self::assertStringContainsString('> =HYPERLINK', $export['body']);
		self::assertSame('text/markdown; charset=utf-8', $export['contentType']);
	}

	public function testJsonRoundTripsTypedData(): void
	{
		$export = $this->e->json('Book', $this->annotations());
		$decoded = json_decode($export['body'], true);
		self::assertIsArray($decoded);
		self::assertSame(7, $decoded['annotations'][0]['id']);
		self::assertSame('yellow', $decoded['annotations'][0]['color']);
		self::assertSame('epubcfi(/6/4)', $decoded['annotations'][0]['locator']['cfi']);
		self::assertSame('application/json; charset=utf-8', $export['contentType']);
	}

	public function testCsvIsFormulaSafe(): void
	{
		$export = $this->e->csv('Book', $this->annotations());
		$lines = explode("\r\n", trim($export['body']));
		self::assertStringStartsWith('id,book,kind', $lines[0]);
		self::assertStringContainsString("'=HYPERLINK", $lines[1]);
		self::assertStringNotContainsString(',=HYPERLINK', $export['body']);
		self::assertSame('text/csv; charset=utf-8', $export['contentType']);
	}

	public function testFilenameIsSanitized(): void {
		$export = $this->e->markdown("evil\r\nX-Injected: 1\"/../name", []);
		self::assertStringNotContainsString("\r", $export['filename']);
		self::assertStringNotContainsString("\n", $export['filename']);
		self::assertStringNotContainsString('/', $export['filename']);
		self::assertStringNotContainsString('"', $export['filename']);
	}
}
