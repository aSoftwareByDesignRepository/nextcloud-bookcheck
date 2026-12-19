<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\CalibreOpfParser;
use PHPUnit\Framework\TestCase;

/**
 * FM-03 / AC-03-6/9/10: Calibre OPF sidecar parsing.
 */
final class CalibreOpfParserTest extends TestCase
{
	private CalibreOpfParser $p;

	protected function setUp(): void
	{
		$this->p = new CalibreOpfParser();
	}

	private function opf(): string
	{
		return <<<XML
<?xml version="1.0" encoding="utf-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uuid_id">
 <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
  <dc:title>Test Book</dc:title>
  <dc:creator opf:file-as="Author, Test" opf:role="aut">Test Author</dc:creator>
  <dc:creator>Second Author</dc:creator>
  <dc:language>en</dc:language>
  <dc:publisher>Test Press</dc:publisher>
  <dc:date>2020-05-01T00:00:00+00:00</dc:date>
  <dc:description>&lt;p&gt;A &lt;b&gt;great&lt;/b&gt; book.&lt;/p&gt;</dc:description>
  <dc:subject>Science</dc:subject>
  <dc:subject>Fiction</dc:subject>
  <dc:identifier id="uuid_id" opf:scheme="uuid">urn:uuid:12345678-1234</dc:identifier>
  <dc:identifier opf:scheme="ISBN">9783161484100</dc:identifier>
  <dc:identifier opf:scheme="AMAZON">B000FC0SIM</dc:identifier>
  <dc:identifier opf:scheme="GOODREADS">12345</dc:identifier>
  <meta name="calibre:series" content="Test Series"/>
  <meta name="calibre:series_index" content="2.5"/>
  <meta name="calibre:title_sort" content="Book, Test"/>
  <meta name="calibre:rating" content="8"/>
  <meta name="calibre:timestamp" content="2020-01-01T00:00:00+00:00"/>
  <meta name="calibre:user_metadata:#mystery" content="{}"/>
  <meta name="cover" content="cover1"/>
 </metadata>
 <manifest>
  <item id="cover1" href="cover.jpg" media-type="image/jpeg"/>
  <item id="html1" href="index.html" media-type="application/xhtml+xml"/>
 </manifest>
 <spine><itemref idref="html1"/></spine>
</package>
XML;
	}

	public function testFullCalibreOpf(): void
	{
		$r = $this->p->parse($this->opf());
		self::assertSame('Test Book', $r['title']);
		self::assertSame('Book, Test', $r['titleSort']);
		self::assertSame(['Test Author', 'Second Author'], $r['authors']);
		self::assertSame('Author, Test', $r['authorSort']);
		self::assertSame('en', $r['languages'][0]);
		self::assertSame('Test Press', $r['publisher']);
		self::assertSame('2020-05-01T00:00:00+00:00', $r['publishedAt']);
		self::assertSame('A great book.', $r['description']);
		self::assertSame(['Science', 'Fiction'], $r['tags']);
		self::assertSame('Test Series', $r['series']);
		self::assertSame(2.5, $r['seriesIndex']);
		self::assertSame(4, $r['rating'], 'Calibre 8/10 → 4/5 stars');
		self::assertSame('cover.jpg', $r['coverHref']);
		self::assertSame('12345678-1234', $r['uuid']);
		self::assertSame('2020-01-01T00:00:00+00:00', $r['timestamp']);
		self::assertContains('calibre:user_metadata:#mystery', $r['skippedColumns'], 'custom columns are never guessed into first-class fields');
	}

	public function testIdentifiersKeepTheirTypedProvenance(): void
	{
		$r = $this->p->parse($this->opf());
		$byType = [];
		foreach ($r['identifiers'] as $identifier) {
			$byType[$identifier['type']] = $identifier['value'];
		}
		self::assertSame('9783161484100', $byType['isbn']);
		self::assertSame('B000FC0SIM', $byType['asin'], 'explicit Amazon scheme stays ASIN');
		self::assertSame('12345', $byType['goodreads']);
		foreach ($r['identifiers'] as $identifier) {
			self::assertSame('calibre-opf', $identifier['provenance']);
		}
	}

	public function testMinimalOpfYieldsNulls(): void
	{
		$r = $this->p->parse('<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Only Title</dc:title></metadata></package>');
		self::assertSame('Only Title', $r['title']);
		self::assertNull($r['series']);
		self::assertNull($r['rating']);
		self::assertSame([], $r['authors']);
		self::assertNull($r['coverHref']);
	}

	public function testMalformedXmlThrows(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->p->parse('<not-closed>');
	}

	public function testOversizedOpfThrowsBeforeParsing(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->p->parse(str_repeat('x', CalibreOpfParser::MAX_OPF_BYTES + 1));
	}

	public function testControlCharsAreStripped(): void
	{
		$r = $this->p->parse('<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Ti&#9;tle&#10;Here</dc:title><dc:creator>Au&#9;thor</dc:creator></metadata></package>');
		self::assertSame('Ti tle Here', $r['title']);
		self::assertSame(['Au thor'], $r['authors']);
	}

	public function testZeroRatingIsNoRating(): void
	{
		$r = $this->p->parse('<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf"><meta name="calibre:rating" content="0"/></metadata></package>');
		self::assertNull($r['rating']);
	}
}
