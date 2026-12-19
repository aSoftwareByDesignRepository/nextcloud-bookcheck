<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FictionBook 2 (FB2) document reader.
 *
 * Builds safe HTML from a whitelist of FB2 elements; every text node is
 * escaped, every attribute is dropped except embedded-image references which
 * are rewritten to opaque tokens resolved against the document's own
 * `<binary>` payloads. No external reference survives.
 *
 * Pure PHP (DOM/libxml): no I/O, no Nextcloud dependencies, unit-testable.
 */
final class Fb2Document
{
	public const MAX_FILE_BYTES = 32 * 1024 * 1024;
	public const MAX_CHAPTER_BYTES = 8 * 1024 * 1024;
	public const MAX_CHAPTERS = 2000;
	public const MAX_IMAGES = 100;
	public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
	public const MAX_TOTAL_IMAGE_BYTES = 32 * 1024 * 1024;
	private const MAX_DEPTH = 12;

	/** @var array<string,array{bytes:string,mime:string}> */
	private array $binaries = [];

	/** @var list<array{href:string,label:string,html:string}> */
	private array $chapters = [];

	/**
	 * @throws \InvalidArgumentException 'too_large'|'invalid'|'entity_unsafe'
	 */
	public static function open(string $xml): self
	{
		if (strlen($xml) > self::MAX_FILE_BYTES) {
			throw new \InvalidArgumentException('too_large');
		}
		if (stripos($xml, '<!ENTITY') !== false) {
			// Internal entity expansion is the billion-laughs vector.
			throw new \InvalidArgumentException('entity_unsafe');
		}
		$doc = new self();
		$doc->parse($xml);
		return $doc;
	}

	/** @return list<array{href:string,label:string,level:int}> */
	public function toc(): array
	{
		return array_map(static fn(array $c): array => ['href' => $c['href'], 'label' => $c['label'], 'level' => 0], $this->chapters);
	}

	/**
	 * @return array{href:string,html:string,nextHref:?string,prevHref:?string,progression:float}
	 * @throws \InvalidArgumentException 'not_found'
	 */
	public function chapter(string $href): array
	{
		$count = count($this->chapters);
		foreach ($this->chapters as $index => $chapter) {
			if ($chapter['href'] === $href) {
				return [
					'href' => $href,
					'html' => $chapter['html'],
					'nextHref' => $index + 1 < $count ? $this->chapters[$index + 1]['href'] : null,
					'prevHref' => $index > 0 ? $this->chapters[$index - 1]['href'] : null,
					'progression' => $count > 1 ? round($index / ($count - 1), 4) : 0.0,
				];
			}
		}
		throw new \InvalidArgumentException('not_found');
	}

	/** @return array{bytes:string,mime:string}|null */
	public function image(string $id): ?array
	{
		return $this->binaries[$id] ?? null;
	}

	/* ---------------- parsing ---------------- */

	private function parse(string $xml): void
	{
		$previous = libxml_use_internal_errors(true);
		$entityLoader = libxml_get_external_entity_loader();
		libxml_set_external_entity_loader(static fn() => null);
		try {
			$dom = new \DOMDocument();
			$loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
		} finally {
			libxml_set_external_entity_loader($entityLoader);
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		if (!$loaded || !$dom->documentElement instanceof \DOMElement) {
			throw new \InvalidArgumentException('invalid');
		}

		$xpath = new \DOMXPath($dom);
		$imageBudget = self::MAX_TOTAL_IMAGE_BYTES;
		$imageCount = 0;
		foreach ($xpath->query('//*[local-name()="binary"]') ?: [] as $binary) {
			if (!$binary instanceof \DOMElement || $imageCount >= self::MAX_IMAGES) {
				continue;
			}
			$id = trim($binary->getAttribute('id'));
			if ($id === '' || preg_match('/^[A-Za-z0-9._-]{1,128}$/', $id) !== 1) {
				continue;
			}
			$mime = strtolower(trim($binary->getAttribute('content-type')));
			if (!str_starts_with($mime, 'image/')) {
				continue;
			}
			$decoded = base64_decode(preg_replace('/\s+/', '', $binary->textContent) ?? '', true);
			if (!is_string($decoded) || $decoded === '' || strlen($decoded) > self::MAX_IMAGE_BYTES || strlen($decoded) > $imageBudget) {
				continue;
			}
			$detected = self::imageMime($decoded);
			if ($detected === null) {
				continue;
			}
			$imageBudget -= strlen($decoded);
			$imageCount++;
			$this->binaries[$id] = ['bytes' => $decoded, 'mime' => $detected];
		}

		$bodyIndex = 0;
		foreach ($xpath->query('/*[local-name()="FictionBook"]/*[local-name()="body"]') ?: [] as $body) {
			if (!$body instanceof \DOMElement || count($this->chapters) >= self::MAX_CHAPTERS) {
				continue;
			}
			$bodyIndex++;
			$sectionIndex = 0;
			$hasSections = false;
			foreach ($body->childNodes as $child) {
				if ($child instanceof \DOMElement && $child->localName === 'section' && count($this->chapters) < self::MAX_CHAPTERS) {
					$hasSections = true;
					$sectionIndex++;
					$this->chapters[] = [
						'href' => 'body-' . $bodyIndex . '-section-' . $sectionIndex . '.xhtml',
						'label' => $this->sectionLabel($child, $sectionIndex),
						'html' => $this->renderChildren($child, 0),
					];
				}
			}
			if (!$hasSections && count($this->chapters) < self::MAX_CHAPTERS) {
				$this->chapters[] = [
					'href' => 'body-' . $bodyIndex . '.xhtml',
					'label' => $this->sectionLabel($body, 1),
					'html' => $this->renderChildren($body, 0),
				];
			}
		}
		if ($this->chapters === []) {
			$root = $dom->documentElement;
			$this->chapters[] = [
				'href' => 'body-1.xhtml',
				'label' => 'Book',
				'html' => $this->renderChildren($root, 0),
			];
		}
	}

	private function sectionLabel(\DOMElement $section, int $index): string
	{
		$xpath = new \DOMXPath($section->ownerDocument);
		foreach (['.//*[local-name()="title"]', './/*[local-name()="subtitle"]', './/*[local-name()="strong"]'] as $query) {
			$nodes = $xpath->query($query, $section);
			if ($nodes !== false && $nodes->length > 0) {
				$label = trim(preg_replace('/\s+/u', ' ', $nodes->item(0)?->textContent ?? '') ?? '');
				if ($label !== '') {
					return mb_substr($label, 0, 200);
				}
			}
		}
		return 'Section ' . $index;
	}

	/* ---------------- rendering ---------------- */

	private function renderChildren(\DOMNode $node, int $depth): string
	{
		$out = '';
		foreach ($node->childNodes as $child) {
			$out .= $this->renderNode($child, $depth);
			if (strlen($out) > self::MAX_CHAPTER_BYTES) {
				return substr($out, 0, self::MAX_CHAPTER_BYTES)
					. '<p><em>This section is too long to display completely. Download the book to read the rest.</em></p>';
			}
		}
		return $out;
	}

	private function renderNode(\DOMNode $node, int $depth): string
	{
		if ($node instanceof \DOMText) {
			return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}
		if (!$node instanceof \DOMElement || $depth > self::MAX_DEPTH) {
			return '';
		}
		$tag = strtolower($node->localName);
		if (in_array($tag, ['description', 'binary', 'script', 'stylesheet'], true)) {
			return '';
		}
		$inner = $this->renderChildren($node, $depth + 1);
		return match ($tag) {
			'p' => '<p>' . $inner . '</p>',
			'emphasis' => '<em>' . $inner . '</em>',
			'strong' => '<strong>' . $inner . '</strong>',
			'strikethrough' => '<del>' . $inner . '</del>',
			'sub' => '<sub>' . $inner . '</sub>',
			'sup' => '<sup>' . $inner . '</sup>',
			'code' => '<code>' . $inner . '</code>',
			'title' => '<h2 class="fb2-title">' . $inner . '</h2>',
			'subtitle' => '<h3 class="fb2-subtitle">' . $inner . '</h3>',
			'epigraph', 'annotation', 'cite', 'poem' => '<blockquote class="fb2-' . $tag . '">' . $inner . '</blockquote>',
			'stanza' => '<div class="fb2-stanza">' . $inner . '</div>',
			'v' => '<p class="fb2-v">' . $inner . '</p>',
			'text-author' => '<p class="fb2-text-author"><em>' . $inner . '</em></p>',
			'empty-line' => '<p class="fb2-empty-line" aria-hidden="true"></p>',
			'table' => '<table>' . $inner . '</table>',
			'tr' => '<tr>' . $inner . '</tr>',
			'td' => '<td>' . $inner . '</td>',
			'th' => '<th>' . $inner . '</th>',
			'section' => '<div class="fb2-subsection">' . $inner . '</div>',
			'image' => $this->renderImage($node),
			'a' => $inner,
			default => $inner,
		};
	}

	private function renderImage(\DOMElement $node): string
	{
		$xlink = $node->getAttributeNS('http://www.w3.org/1999/xlink', 'href');
		$href = $xlink !== '' ? $xlink : $node->getAttribute('href');
		$href = ltrim(trim($href), '#');
		if ($href === '' || !isset($this->binaries[$href])) {
			return '';
		}
		return '<img src="fb2-image-' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" alt="">';
	}

	private static function imageMime(string $bytes): ?string
	{
		if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
			return 'image/jpeg';
		}
		if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
			return 'image/png';
		}
		if (str_starts_with($bytes, 'GIF8')) {
			return 'image/gif';
		}
		if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
			return 'image/webp';
		}
		return null;
	}
}
