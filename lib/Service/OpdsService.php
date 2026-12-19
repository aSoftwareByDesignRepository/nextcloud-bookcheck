<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\IURLGenerator;

/**
 * FM-11: OPDS 1.2 / Atom feed builder.
 *
 * All values are written through DOM text nodes (no string concatenation
 * into XML), so titles/authors/filenames cannot break the document.
 */
class OpdsService
{
	public const ATOM = 'http://www.w3.org/2005/Atom';
	public const OPDS = 'http://opds-spec.org/2010/catalog';
	public const DC = 'http://purl.org/dc/terms/';
	public const OPENSEARCH = 'http://a9.com/-/spec/opensearch/1.1/';
	public const REL_ACQUISITION = 'http://opds-spec.org/acquisition';
	public const REL_IMAGE = 'http://opds-spec.org/image';
	public const REL_THUMBNAIL = 'http://opds-spec.org/image/thumbnail';

	public function __construct(private IURLGenerator $urlGenerator)
	{
	}

	public function opdsBase(): string
	{
		return rtrim($this->urlGenerator->linkToRoute('bookcheck.opds.root'), '/');
	}

	/**
	 * @param list<array<string,mixed>> $entries
	 * @param list<array{rel:string,href:string,type:string,title?:string}> $links
	 */
	public function feed(string $id, string $title, string $selfUrl, array $entries, array $links = [], bool $navigation = false): string
	{
		$doc = new \DOMDocument('1.0', 'UTF-8');
		$feed = $doc->createElementNS(self::ATOM, 'feed');
		$feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:opds', self::OPDS);
		$feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', self::DC);
		$feed->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:opensearch', self::OPENSEARCH);
		$doc->appendChild($feed);

		$this->child($doc, $feed, 'id', $id);
		$this->child($doc, $feed, 'title', $title);
		$this->child($doc, $feed, 'updated', gmdate('Y-m-d\TH:i:s\Z'));
		$this->link($doc, $feed, 'self', $selfUrl, $this->feedType($navigation));
		$this->link($doc, $feed, 'start', $this->opdsBase(), $this->feedType(true));
		foreach ($links as $link) {
			$this->link($doc, $feed, $link['rel'], $link['href'], $link['type'], $link['title'] ?? null);
		}

		foreach ($entries as $entry) {
			$node = $doc->createElementNS(self::ATOM, 'entry');
			$feed->appendChild($node);
			$this->child($doc, $node, 'id', (string)$entry['id']);
			$this->child($doc, $node, 'title', (string)$entry['title']);
			$this->child($doc, $node, 'updated', (string)($entry['updated'] ?? gmdate('Y-m-d\TH:i:s\Z')));
			foreach ($entry['authors'] ?? [] as $author) {
				$authorNode = $doc->createElementNS(self::ATOM, 'author');
				$this->child($doc, $authorNode, 'name', (string)$author);
				$node->appendChild($authorNode);
			}
			foreach ($entry['dc'] ?? [] as $name => $value) {
				$el = $doc->createElementNS(self::DC, 'dc:' . $name);
				$el->appendChild($doc->createTextNode((string)$value));
				$node->appendChild($el);
			}
			foreach ($entry['categories'] ?? [] as $category) {
				$cat = $doc->createElementNS(self::ATOM, 'category');
				$cat->setAttribute('term', (string)$category);
				$node->appendChild($cat);
			}
			if (!empty($entry['summary'])) {
				$this->child($doc, $node, 'summary', (string)$entry['summary']);
			}
			foreach ($entry['links'] ?? [] as $link) {
				$this->link($doc, $node, $link['rel'], $link['href'], $link['type'], $link['title'] ?? null, $link['length'] ?? null);
			}
		}

		$out = $doc->saveXML();
		return $out !== false ? $out : '';
	}

	/**
	 * @param array{id:int,title:string,updated:int,authors:list<string>,summary?:?string,language?:?string,isbn?:?string,links:list<array<string,mixed>>,categories?:list<string>} $book
	 * @return array<string,mixed>
	 */
	public function bookEntry(array $book, string $bookUrl): array
	{
		return [
			'id' => 'urn:bookcheck:book:' . $book['id'],
			'title' => $book['title'],
			'updated' => gmdate('Y-m-d\TH:i:s\Z', $book['updated']),
			'authors' => $book['authors'],
			'dc' => array_filter([
				'language' => $book['language'] ?? null,
				'identifier' => $book['isbn'] ?? null,
			]),
			'categories' => $book['categories'] ?? [],
			'summary' => $book['summary'] ?? null,
			'links' => array_merge([
				['rel' => 'http://opds-spec.org/image', 'href' => $bookUrl . '/cover', 'type' => 'image/png'],
				['rel' => self::REL_THUMBNAIL, 'href' => $bookUrl . '/cover', 'type' => 'image/png'],
			], $book['links']),
		];
	}

	/** @return array<string,mixed> */
	public function navigationEntry(string $id, string $title, string $href, ?string $summary = null): array
	{
		return [
			'id' => $id,
			'title' => $title,
			'summary' => $summary,
			'links' => [[
				'rel' => 'subsection',
				'href' => $href,
				'type' => $this->feedType(true),
			]],
		];
	}

	public function acquisitionMime(string $format): string
	{
		return match (strtolower($format)) {
			'epub', 'kepub' => 'application/epub+zip',
			'pdf' => 'application/pdf',
			'mobi' => 'application/x-mobipocket-ebook',
			'azw3', 'azw' => 'application/vnd.amazon.ebook',
			'fb2' => 'application/x-fictionbook+xml',
			'cbz' => 'application/vnd.comicbook+zip',
			'cbr' => 'application/vnd.comicbook-rar',
			'cb7' => 'application/x-cb7',
			'djvu' => 'image/vnd.djvu',
			'txt' => 'text/plain',
			default => 'application/octet-stream',
		};
	}

	public function feedType(bool $navigation): string
	{
		return 'application/atom+xml;profile=opds-catalog;kind=' . ($navigation ? 'navigation' : 'acquisition');
	}

	/** @param array<string,mixed>|null $entry */
	private function child(\DOMDocument $doc, \DOMNode $parent, string $name, string $text): \DOMElement
	{
		$el = $doc->createElementNS(self::ATOM, $name);
		$el->appendChild($doc->createTextNode($text));
		$parent->appendChild($el);
		return $el;
	}

	private function link(\DOMDocument $doc, \DOMNode $parent, string $rel, string $href, string $type, ?string $title = null, ?int $length = null): void
	{
		$link = $doc->createElementNS(self::ATOM, 'link');
		$link->setAttribute('rel', $rel);
		$link->setAttribute('href', $href);
		$link->setAttribute('type', $type);
		if ($title !== null && $title !== '') {
			$link->setAttribute('title', $title);
		}
		if ($length !== null && $length >= 0) {
			$link->setAttribute('length', (string)$length);
		}
		$parent->appendChild($link);
	}
}
