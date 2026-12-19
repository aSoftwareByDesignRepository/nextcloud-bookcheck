<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\BookMetadataExtractor;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * AC-02-5 / AC-04-1 / NFR-20 / SEC-14: bounded parser fixtures.
 */
final class BookMetadataExtractorTest extends TestCase
{
	private BookMetadataExtractor $x;
	/** @var list<string> */
	private array $tmp = [];

	protected function setUp(): void
	{
		$this->x = new BookMetadataExtractor();
	}

	protected function tearDown(): void
	{
		foreach ($this->tmp as $path) {
			if (is_file($path)) {
				@unlink($path);
			}
		}
		$this->tmp = [];
	}

	private function tempFile(string $suffix, string $contents = ''): string
	{
		$path = sys_get_temp_dir() . '/bkc-test-' . bin2hex(random_bytes(6)) . $suffix;
		file_put_contents($path, $contents);
		$this->tmp[] = $path;
		return $path;
	}

	private function pngBytes(): string
	{
		return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
	}

	private function makeEpub(?string $opfPath = 'OEBPS/content.opf', ?string $opfXml = null, array $extraEntries = []): string
	{
		$path = $this->tempFile('.epub');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString('mimetype', 'application/epub+zip');
		$opfPath ??= 'OEBPS/content.opf';
		$container = '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="' . htmlspecialchars($opfPath) . '" media-type="application/oebps-package+xml"/></rootfiles></container>';
		$zip->addFromString('META-INF/container.xml', $container);
		$opfXml ??= '<?xml version="1.0" encoding="utf-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
 <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
  <dc:title>The Test Book</dc:title>
  <dc:creator>Ada Lovelace</dc:creator>
  <dc:creator>Charles Babbage</dc:creator>
  <dc:language>en</dc:language>
  <dc:publisher>Test Press</dc:publisher>
  <dc:date>2020-05-01</dc:date>
  <dc:description>&lt;p&gt;A &lt;b&gt;great&lt;/b&gt; book.&lt;/p&gt;</dc:description>
  <dc:identifier id="isbn">urn:isbn:9783161484100</dc:identifier>
  <dc:identifier id="uuid">urn:uuid:12345678-1234-1234-1234-123456789012</dc:identifier>
  <dc:subject>Science</dc:subject>
  <meta name="calibre:series" content="Test Series"/>
  <meta name="calibre:series_index" content="2"/>
  <meta name="cover" content="cover-img"/>
 </metadata>
 <manifest>
  <item id="cover-img" href="images/cover.png" media-type="image/png" properties="cover-image"/>
  <item id="ch1" href="ch1.xhtml" media-type="application/xhtml+xml"/>
  <item id="ch2" href="ch2.xhtml" media-type="application/xhtml+xml"/>
 </manifest>
 <spine><itemref idref="ch1"/><itemref idref="ch2"/></spine>
</package>';
		$zip->addFromString($opfPath, $opfXml);
		if ($opfPath === 'OEBPS/content.opf') {
			$zip->addFromString('OEBPS/images/cover.png', $this->pngBytes());
		}
		foreach ($extraEntries as $name => $data) {
			$zip->addFromString($name, $data);
		}
		$zip->close();
		return $path;
	}

	public function testEpubExtractsEmbeddedMetadataAndCover(): void
	{
		$result = $this->x->extractFromPath($this->makeEpub(), 'epub', 'Fallback');
		self::assertSame('The Test Book', $result['title']);
		self::assertSame(['Ada Lovelace', 'Charles Babbage'], $result['authors']);
		self::assertSame('en', $result['language']);
		self::assertSame('Test Press', $result['publisher']);
		self::assertSame(2020, $result['publishedYear']);
		self::assertSame("A great book.", $result['description']);
		self::assertSame('Test Series', $result['series']);
		self::assertSame(2.0, $result['seriesIndex']);
		self::assertSame(2, $result['pageCount']);
		self::assertSame(['Science'], $result['subjects']);
		self::assertSame('image/png', $result['coverMime']);
		self::assertNotFalse($result['coverBytes']);
		self::assertSame($this->pngBytes(), $result['coverBytes']);
		$isbn = array_values(array_filter($result['identifiers'], static fn(array $i): bool => $i['type'] === 'isbn'));
		self::assertSame('urn:isbn:9783161484100', $isbn[0]['rawValue']);
		self::assertSame('embedded-opf', $isbn[0]['provenance']);
		self::assertSame([], $result['errors']);
	}

	public function testEpubOpfTraversalIsRejected(): void
	{
		$result = $this->x->extractFromPath($this->makeEpub('../../evil.opf'), 'epub');
		self::assertContains('epub_opf_path_invalid', $result['errors']);
	}

	public function testEpubZipBombRatioIsRejected(): void
	{
		$path = $this->makeEpub(null, null, ['OEBPS/bomb.bin' => str_repeat("\0", 2 * 1024 * 1024)]);
		$result = $this->x->extractFromPath($path, 'epub');
		self::assertContains('archive_ratio_limit', $result['errors']);
	}

	public function testCorruptEpubIsNonFatalWithFallbackTitle(): void
	{
		$path = $this->tempFile('.epub', 'this is not a zip file');
		$result = $this->x->extractFromPath($path, 'epub', 'Fallback Title');
		self::assertSame('Fallback Title', $result['title']);
		self::assertContains('archive_unreadable', $result['errors']);
	}

	public function testEmptyFileIsNonFatal(): void
	{
		$result = $this->x->extractFromPath($this->tempFile('.epub', ''), 'epub', 'Empty');
		self::assertSame('Empty', $result['title']);
		self::assertContains('archive_empty', $result['errors']);
	}

	public function testFb2ExtractsMetadataIsbnAndCover(): void
	{
		$cover = $this->pngBytes();
		$xml = '<?xml version="1.0" encoding="utf-8"?>
<FictionBook xmlns="http://www.gribuser.ru/xml/fictionbook/2.0" xmlns:l="http://www.w3.org/1999/xlink">
 <description>
  <title-info>
   <genre>sf</genre>
   <author><first-name>Ivan</first-name><last-name>Petrov</last-name></author>
   <book-title>Test FB2</book-title>
   <annotation>An FB2 annotation</annotation>
   <coverpage><image l:href="#cover.png"/></coverpage>
   <lang>ru</lang>
  </title-info>
  <publish-info><publisher>FB2 Press</publisher><year>1999</year><isbn>9783161484100</isbn></publish-info>
 </description>
 <body><section><p>text</p></section></body>
 <binary id="cover.png" content-type="image/png">' . base64_encode($cover) . '</binary>
</FictionBook>';
		$result = $this->x->extractFromPath($this->tempFile('.fb2', $xml), 'fb2');
		self::assertSame('Test FB2', $result['title']);
		self::assertSame(['Ivan Petrov'], $result['authors']);
		self::assertSame('ru', $result['language']);
		self::assertSame('FB2 Press', $result['publisher']);
		self::assertSame(1999, $result['publishedYear']);
		self::assertSame('An FB2 annotation', $result['description']);
		self::assertSame($cover, $result['coverBytes']);
		self::assertSame('image/png', $result['coverMime']);
		self::assertSame('9783161484100', $result['identifiers'][0]['rawValue']);
		self::assertSame('fb2', $result['identifiers'][0]['provenance']);
		self::assertSame(['sf'], $result['subjects']);
	}

	public function testCbzReadsComicInfoAndFirstImageCover(): void
	{
		$path = $this->tempFile('.cbz');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString('ComicInfo.xml', '<?xml version="1.0"?><ComicInfo><Series>My Comic</Series><Volume>2</Volume><Number>3</Number><Writer>Comic Writer</Writer><Publisher>Comic Press</Publisher><Year>2018</Year><Summary>Comic summary</Summary><Genre>Action, Drama</Genre><GTIN>9783161484100</GTIN></ComicInfo>');
		$zip->addFromString('page10.png', $this->pngBytes());
		$zip->addFromString('page02.png', $this->pngBytes());
		$zip->close();
		$result = $this->x->extractFromPath($path, 'cbz');
		self::assertSame('My Comic', $result['title']);
		self::assertSame('My Comic', $result['series']);
		self::assertSame(2.3, $result['seriesIndex']);
		self::assertSame(['Comic Writer'], $result['authors']);
		self::assertSame('Comic Press', $result['publisher']);
		self::assertSame(2018, $result['publishedYear']);
		self::assertSame(2, $result['pageCount']);
		self::assertSame(['Action', 'Drama'], $result['subjects']);
		self::assertSame('9783161484100', $result['identifiers'][0]['rawValue']);
		self::assertSame('comicinfo-gtin', $result['identifiers'][0]['provenance']);
		self::assertSame('image/png', $result['coverMime']);
	}

	public function testPdfExtractsInfoPagesAndXmpIsbn(): void
	{
		$pdf = "%PDF-1.4\n"
			. "1 0 obj<</Type/Page/Parent 2 0 R>>endobj\n"
			. "2 0 obj<</Type/Pages/Count 2/Kids[1 0 R 3 0 R]>>endobj\n"
			. "3 0 obj<</Type/Page/Parent 2 0 R>>endobj\n"
			. "4 0 obj<</Title (My PDF Title)/Author (Jane Doe)/CreationDate (D:20210101)>>endobj\n"
			. "5 0 obj<</dc:title xmlns:dc=\"http://purl.org/dc/elements/1.1/\">XMP Title</dc:title><dc:identifier xmlns:dc=\"http://purl.org/dc/elements/1.1/\">urn:isbn:9783161484100</dc:identifier>>endobj>\n"
			. "trailer<</Root 2 0 R>>\n%%EOF";
		$result = $this->x->extractFromPath($this->tempFile('.pdf', $pdf), 'pdf');
		self::assertSame('My PDF Title', $result['title']);
		self::assertSame(['Jane Doe'], $result['authors']);
		self::assertSame(2021, $result['publishedYear']);
		self::assertSame(2, $result['pageCount']);
		self::assertSame('9783161484100', $result['identifiers'][0]['rawValue']);
		self::assertSame('pdf-xmp', $result['identifiers'][0]['provenance']);
		self::assertNotContains('pdf_encrypted', $result['errors']);
	}

	public function testEncryptedPdfIsFlaggedNotFatal(): void
	{
		$pdf = "%PDF-1.4\n1 0 obj<</Type/Page>>endobj\ntrailer<</Encrypt 9 0 R>>\n%%EOF";
		$result = $this->x->extractFromPath($this->tempFile('.pdf', $pdf), 'pdf', 'Locked');
		self::assertContains('pdf_encrypted', $result['errors']);
		self::assertSame('Locked', $result['title']);
	}

	public function testMobiExtractsExthTitleAuthorIsbnAndAsin(): void
	{
		$path = $this->tempFile('.mobi', $this->buildMobi('MOBI Title', 'MOBI Author', '9783161484100', 'B000FC0SIM'));
		$result = $this->x->extractFromPath($path, 'mobi');
		self::assertSame('MOBI Title', $result['title']);
		self::assertSame(['MOBI Author'], $result['authors']);
		self::assertSame('en', $result['language']);
		$isbn = array_values(array_filter($result['identifiers'], static fn(array $i): bool => $i['type'] === 'isbn'));
		$asin = array_values(array_filter($result['identifiers'], static fn(array $i): bool => $i['type'] === 'asin'));
		self::assertSame('9783161484100', $isbn[0]['rawValue']);
		self::assertSame('B000FC0SIM', $asin[0]['rawValue']);
		self::assertSame('mobi', $isbn[0]['provenance']);
	}

	private function buildMobi(string $title, string $author, string $isbn, string $asin): string
	{
		$exthRecords = '';
		$addExth = static function (int $type, string $data) use (&$exthRecords): void {
			$exthRecords .= pack('N', $type) . pack('N', strlen($data) + 8) . $data;
		};
		$addExth(100, $author);
		$addExth(104, $isbn);
		$addExth(113, $asin);
		$addExth(524, 'en');
		$exth = 'EXTH' . pack('N', 12 + strlen($exthRecords)) . pack('N', 4) . $exthRecords;

		$mobiHeader = str_pad('', 232, "\0");
		$mobiHeader = substr_replace($mobiHeader, 'MOBI', 0, 4);
		$mobiHeader = substr_replace($mobiHeader, pack('N', 232), 4, 4);
		$mobiHeader = substr_replace($mobiHeader, pack('N', 2), 12, 4); // UTF-8
		$fullName = $title;
		$fullNameOffset = 16 + 232 + strlen($exth);
		$mobiHeader = substr_replace($mobiHeader, pack('N', $fullNameOffset), 68, 4);
		$mobiHeader = substr_replace($mobiHeader, pack('N', strlen($fullName)), 72, 4);
		$mobiHeader = substr_replace($mobiHeader, pack('N', 0x40), 128, 4);

		$palmDoc = pack('n', 1) . pack('n', 0) . pack('N', 100) . pack('n', 1) . pack('n', 4096) . pack('n', 0) . pack('n', 0);
		$record0 = $palmDoc . $mobiHeader . $exth . $fullName;

		$header = str_pad('mobi-title', 32, "\0");
		$header .= pack('n', 0) . pack('n', 0); // attributes, version
		$header .= pack('N', 0) . pack('N', 0) . pack('N', 0); // dates
		$header .= pack('N', 0) . pack('N', 0) . pack('N', 0); // mod number, appinfo, sortinfo
		$header .= 'BOOK' . 'MOBI';
		$header .= pack('N', 1) . pack('N', 0) . pack('n', 1); // unique seed, next record list, numRecords

		$recordOffset = strlen($header) + 8; // one record info entry
		$recordInfo = pack('N', $recordOffset) . "\0" . substr(pack('N', 0), 1, 3);
		return $header . $recordInfo . $record0;
	}

	public function testUnsupportedFormatIsHonest(): void
	{
		$result = $this->x->extractFromPath($this->tempFile('.xyz', 'data'), 'xyz', 'Name');
		self::assertContains('unsupported_format', $result['errors']);
		self::assertSame('Name', $result['title']);
	}

	public function testDjvuMagicDetection(): void
	{
		$djvu = 'AT&TFORM' . pack('N', 24) . 'DJVU' . 'INFO' . pack('N', 10) . pack('n', 600) . pack('n', 800) . 'FORM:DJVU';
		$result = $this->x->extractFromPath($this->tempFile('.djvu', $djvu), 'djvu', 'DjVu Book');
		self::assertNotContains('djvu_invalid_magic', $result['errors']);
		self::assertSame(1, $result['pageCount']);
	}
}
