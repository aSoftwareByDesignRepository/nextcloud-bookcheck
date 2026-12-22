<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\OpdsService;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * FM-11: OPDS feed shape, escaping and MIME contracts.
 */
final class OpdsServiceTest extends TestCase
{
	private OpdsService $s;

	protected function setUp(): void
	{
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRoute')->willReturnCallback(static fn(string $route, array $params = []): string => '/apps/bookcheck/opds/' . ($params ? '?' . http_build_query($params) : ''));
		$this->s = new OpdsService($url);
	}

	public function testNavigationFeedIsWellFormedAndEscaped(): void
	{
		$entry = $this->s->navigationEntry('urn:test:1', '<script>alert(1)</script> & "quotes"', '/apps/bookcheck/opds/all');
		$xml = $this->s->feed('urn:test:root', 'Catalog <&>', '/apps/bookcheck/opds/', [$entry]);
		$doc = new \DOMDocument();
		self::assertTrue($doc->loadXML($xml), 'feed must be well-formed XML');
		self::assertStringNotContainsString('<script>', $xml);
		self::assertStringContainsString('&lt;script&gt;', $xml);
		self::assertStringContainsString('profile=opds-catalog;kind=navigation', $xml);
		self::assertStringContainsString('xmlns:opds="http://opds-spec.org/2010/catalog"', $xml);
	}

	public function testAcquisitionEntryCarriesLinksAndDublinCore(): void
	{
		$entry = $this->s->bookEntry([
			'id' => 42,
			'title' => 'Book',
			'updated' => 1700000000,
			'authors' => ['A. Author'],
			'language' => 'en',
			'isbn' => '9783161484100',
			'links' => [[
				'rel' => OpdsService::REL_ACQUISITION,
				'href' => '/apps/bookcheck/opds/books/42/download',
				'type' => 'application/epub+zip',
			]],
		], '/apps/bookcheck/opds/books/42');
		$xml = $this->s->feed('urn:test:list', 'All', '/apps/bookcheck/opds/all', [$entry]);
		$doc = new \DOMDocument();
		self::assertTrue($doc->loadXML($xml));
		self::assertStringContainsString('urn:bookcheck:book:42', $xml);
		self::assertStringContainsString('<name>A. Author</name>', $xml);
		self::assertStringContainsString('<dc:identifier>9783161484100</dc:identifier>', $xml);
		self::assertStringContainsString('rel="http://opds-spec.org/acquisition"', $xml);
		self::assertStringContainsString('type="application/epub+zip"', $xml);
	}

	public function testAcquisitionMimeMap(): void
	{
		self::assertSame('application/epub+zip', $this->s->acquisitionMime('epub'));
		self::assertSame('application/epub+zip', $this->s->acquisitionMime('kepub'));
		self::assertSame('application/pdf', $this->s->acquisitionMime('pdf'));
		self::assertSame('application/x-mobipocket-ebook', $this->s->acquisitionMime('mobi'));
		self::assertSame('application/vnd.amazon.ebook', $this->s->acquisitionMime('azw3'));
		self::assertSame('application/x-fictionbook+xml', $this->s->acquisitionMime('fb2'));
		self::assertSame('application/vnd.comicbook+zip', $this->s->acquisitionMime('cbz'));
		self::assertSame('image/vnd.djvu', $this->s->acquisitionMime('djvu'));
		self::assertSame('application/octet-stream', $this->s->acquisitionMime('weird'));
	}

	public function testFeedCarriesOpenSearchNamespaceAndSearchLink(): void
	{
		$xml = $this->s->feed('urn:test:root', 'Catalog', '/apps/bookcheck/opds/', [], [
			['rel' => 'search', 'href' => '/apps/bookcheck/opds/search.xml', 'type' => 'application/opensearchdescription+xml', 'title' => 'Search BookCheck'],
		], true);
		$doc = new \DOMDocument();
		self::assertTrue($doc->loadXML($xml));
		self::assertStringContainsString('xmlns:opensearch="http://a9.com/-/spec/opensearch/1.1/"', $xml);
		self::assertStringContainsString('rel="search"', $xml);
		self::assertStringContainsString('rel="start"', $xml);
		self::assertStringContainsString('kind=navigation', $xml);
	}

	public function testPagingLinksArePreservedInOrder(): void
	{
		$links = [
			['rel' => 'next', 'href' => '/apps/bookcheck/opds/all?page=2', 'type' => $this->s->feedType(false)],
			['rel' => 'last', 'href' => '/apps/bookcheck/opds/all?page=9', 'type' => $this->s->feedType(false)],
		];
		$xml = $this->s->feed('urn:test:list', 'All', '/apps/bookcheck/opds/all?page=1', [], $links);
		$doc = new \DOMDocument();
		self::assertTrue($doc->loadXML($xml));
		self::assertStringContainsString('rel="next"', $xml);
		self::assertStringContainsString('page=2', $xml);
		self::assertStringContainsString('rel="last"', $xml);
		self::assertStringContainsString('page=9', $xml);
	}

	public function testEmptyDublinCoreValuesAreOmitted(): void
	{
		$entry = $this->s->bookEntry([
			'id' => 7,
			'title' => 'No identifier',
			'updated' => 1700000000,
			'authors' => [],
			'language' => null,
			'isbn' => null,
			'links' => [],
		], '/apps/bookcheck/opds/books/7');
		$xml = $this->s->feed('urn:test:list', 'All', '/apps/bookcheck/opds/all', [$entry]);
		self::assertStringNotContainsString('<dc:identifier></dc:identifier>', $xml);
		self::assertStringNotContainsString('<dc:language></dc:language>', $xml);
	}
}
