<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use ZipArchive;

/**
 * FM-12/FM-21/FM-29: pure-PHP EPUB → KEPUB conversion and audio-free
 * read-along copies. No external binary, no shell, no network.
 *
 * KEPUB algorithm (documented, deterministic):
 * - every non-content entry is copied byte-for-byte;
 * - XHTML/HTML content documents are parsed with DOMDocument (no network,
 *   no external entities) and each text node is split into sentences;
 * - each sentence is wrapped in `<span class="koboSpan" id="kobo.{p}.{s}">`
 *   where p counts block elements and s counts spans inside that block;
 * - script/style/pre/code/svg/math text is left untouched;
 * - a small Kobo stylesheet is appended (Kobo relies on the span ids for
 *   bookmark restore, not on the class styling).
 *
 * The output is not master data: callers store it in appdata keyed by
 * source etag + converter version.
 */
class KepubConverter
{
	public const VERSION = '1.0';
	public const MAX_INPUT_BYTES = 512 * 1024 * 1024;
	public const MAX_SPANS_PER_DOCUMENT = 200000;

	/** @var list<string> */
	private const BLOCK_ELEMENTS = ['address', 'article', 'aside', 'blockquote', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul'];

	/** @var list<string> */
	private const SKIP_ELEMENTS = ['script', 'style', 'pre', 'code', 'svg', 'math', 'textarea'];

	/**
	 * Convert an EPUB to KEPUB.
	 *
	 * @return array{ok:bool,reason:?string,spans:int,documents:int}
	 */
	public function convert(string $sourcePath, string $targetPath, bool $hyphenation = false): array
	{
		$source = $this->open($sourcePath);
		if ($source === null) {
			return ['ok' => false, 'reason' => 'source_unreadable', 'spans' => 0, 'documents' => 0];
		}
		$target = new ZipArchive();
		if ($target->open($targetPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			$source->close();
			return ['ok' => false, 'reason' => 'target_unwritable', 'spans' => 0, 'documents' => 0];
		}

		$spans = 0;
		$documents = 0;
		$failures = 0;
		try {
			for ($i = 0; $i < $source->numFiles; $i++) {
				$stat = $source->statIndex($i);
				if ($stat === false) {
					continue;
				}
				$name = (string)$stat['name'];
				if ($this->isUnsafePath($name)) {
					continue;
				}
				$size = (int)($stat['size'] ?? 0);
				if ($size > self::MAX_INPUT_BYTES) {
					continue;
				}
				$data = $source->getFromIndex($i);
				if (!is_string($data)) {
					continue;
				}
				if ($this->isContentDocument($name)) {
					[$converted, $added] = $this->addKoboSpans($data, $hyphenation);
					if ($converted === null) {
						$failures++;
						$target->addFromString($name, $data); // honest fallback
					} else {
						$target->addFromString($name, $converted);
						$spans += $added;
						$documents++;
					}
				} else {
					$target->addFromString($name, $data);
				}
			}
		} finally {
			$target->close();
			$source->close();
		}

		if ($documents === 0 && $failures > 0) {
			return ['ok' => false, 'reason' => 'no_content_documents', 'spans' => 0, 'documents' => 0];
		}
		return ['ok' => true, 'reason' => $failures > 0 ? 'partial' : null, 'spans' => $spans, 'documents' => $documents];
	}

	/**
	 * Rebuild a read-along EPUB without audio/SMIL so Kobo/KOReader get a
	 * smaller, text-anchored copy. Text anchors are preserved; media
	 * overlay attributes are removed from the OPF manifest/spine.
	 *
	 * @return array{ok:bool,reason:?string,removed:int}
	 */
	public function createAudioFreeCopy(string $sourcePath, string $targetPath): array
	{
		$source = $this->open($sourcePath);
		if ($source === null) {
			return ['ok' => false, 'reason' => 'source_unreadable', 'removed' => 0];
		}
		$target = new ZipArchive();
		if ($target->open($targetPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			$source->close();
			return ['ok' => false, 'reason' => 'target_unwritable', 'removed' => 0];
		}
		$removed = 0;
		try {
			$audioExtensions = ['mp3', 'mp4', 'm4a', 'm4b', 'ogg', 'oga', 'opus', 'wav', 'aac', 'flac'];
			for ($i = 0; $i < $source->numFiles; $i++) {
				$stat = $source->statIndex($i);
				if ($stat === false) {
					continue;
				}
				$name = (string)$stat['name'];
				if ($this->isUnsafePath($name)) {
					continue;
				}
				$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
				$isMediaOverlay = $ext === 'smil' || $ext === 'smi' || in_array($ext, $audioExtensions, true);
				if ($isMediaOverlay) {
					$removed++;
					continue;
				}
				$data = $source->getFromIndex($i);
				if (!is_string($data)) {
					continue;
				}
				if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'opf') {
					$data = $this->stripMediaOverlayManifest($data);
				}
				$target->addFromString($name, $data);
			}
		} finally {
			$target->close();
			$source->close();
		}
		return ['ok' => true, 'reason' => null, 'removed' => $removed];
	}

	private function stripMediaOverlayManifest(string $opf): string
	{
		$doc = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			if (!$doc->loadXML($opf, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
				return $opf;
			}
			$xpath = new \DOMXPath($doc);
			foreach ($xpath->query('//*[local-name()="item"][@media-overlay or @media-type="application/smil+xml"]') ?: [] as $item) {
				$item->parentNode?->removeChild($item);
			}
			foreach ($xpath->query('//*[@media-overlay]') ?: [] as $node) {
				$node->removeAttribute('media-overlay');
			}
			$out = $doc->saveXML();
			return $out !== false ? $out : $opf;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/**
	 * @return array{0:?string,1:int} converted XML or null on failure, span count
	 */
	private function addKoboSpans(string $xhtml, bool $hyphenation): array
	{
		$doc = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			if (!$doc->loadXML($xhtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
				// Tolerate HTML-ish files by loading as HTML without network.
				if (!$doc->loadHTML($xhtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
					return [null, 0];
				}
			}

			$xpath = new \DOMXPath($doc);
			$textNodes = $xpath->query('//text()');
			if ($textNodes === false) {
				return [null, 0];
			}
			$toProcess = [];
			foreach ($textNodes as $node) {
				if (!$node instanceof \DOMText) {
					continue;
				}
				if ($this->hasSkippedAncestor($node)) {
					continue;
				}
				if (trim($node->nodeValue ?? '') === '') {
					continue;
				}
				$toProcess[] = $node;
			}

			$paragraph = 0;
			$segment = 0;
			$currentBlock = null;
			$spans = 0;
			foreach ($toProcess as $node) {
				if ($spans >= self::MAX_SPANS_PER_DOCUMENT) {
					break;
				}
				$block = $this->nearestBlock($node);
				if ($block !== $currentBlock) {
					$currentBlock = $block;
					$paragraph++;
					$segment = 0;
				}
				$sentences = $this->splitSentences((string)$node->nodeValue);
				if ($sentences === []) {
					continue;
				}
				$fragment = $doc->createDocumentFragment();
				foreach ($sentences as $sentence) {
					if ($sentence === '') {
						continue;
					}
					$span = $doc->createElementNS($node->namespaceURI, 'span');
					$span->setAttribute('class', 'koboSpan');
					$segment++;
					$span->setAttribute('id', 'kobo.' . $paragraph . '.' . $segment);
					$span->appendChild($doc->createTextNode($sentence));
					$fragment->appendChild($span);
					$spans++;
				}
				$node->parentNode?->replaceChild($fragment, $node);
			}

			$this->appendKoboStylesheet($doc, $hyphenation);
			$out = $doc->saveXML();
			return [$out !== false ? $out : null, $spans];
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/**
	 * Sentence split that preserves all characters (no text loss):
	 * chunks end after . ! ? … plus following whitespace; CJK without
	 * punctuation stays one span.
	 *
	 * @return list<string>
	 */
	private function splitSentences(string $text): array
	{
		if (trim($text) === '') {
			return [];
		}
		$matches = [];
		if (preg_match_all('/[^.!?…]+(?:[.!?…]+["”’\')]?)?\s*/u', $text, $matches) === false) {
			return [$text];
		}
		$chunks = $matches[0] ?? [];
		$joined = implode('', $chunks);
		if ($joined !== $text) {
			// Regex could not account for every byte (e.g. invalid UTF-8):
			// fall back to one span so no text is ever dropped.
			return [$text];
		}
		return array_values(array_filter($chunks, static fn(string $c): bool => $c !== ''));
	}

	private function hasSkippedAncestor(\DOMNode $node): bool
	{
		$current = $node->parentNode;
		while ($current instanceof \DOMElement) {
			if (in_array(strtolower($current->localName), self::SKIP_ELEMENTS, true)) {
				return true;
			}
			$current = $current->parentNode;
		}
		return false;
	}

	private function nearestBlock(\DOMNode $node): ?\DOMNode
	{
		$current = $node->parentNode;
		while ($current instanceof \DOMElement) {
			if (in_array(strtolower($current->localName), self::BLOCK_ELEMENTS, true)) {
				return $current;
			}
			$current = $current->parentNode;
		}
		return null;
	}

	private function appendKoboStylesheet(\DOMDocument $doc, bool $hyphenation): void
	{
		$head = $doc->getElementsByTagName('head')->item(0);
		if (!$head instanceof \DOMElement) {
			return;
		}
		$css = '.koboSpan { -webkit-text-combine: inherit; }'
			. ($hyphenation ? ' body { -webkit-hyphens: auto; hyphens: auto; }' : '');
		$style = $doc->createElementNS($head->namespaceURI, 'style');
		$style->setAttribute('type', 'text/css');
		$style->appendChild($doc->createTextNode($css));
		$head->appendChild($style);
	}

	private function isContentDocument(string $name): bool
	{
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array($ext, ['xhtml', 'html', 'htm'], true);
	}

	private function isUnsafePath(string $name): bool
	{
		$name = str_replace('\\', '/', $name);
		if ($name === '' || str_starts_with($name, '/') || str_contains($name, "\0")) {
			return true;
		}
		foreach (explode('/', $name) as $part) {
			if ($part === '..') {
				return true;
			}
		}
		return false;
	}

	private function open(string $path): ?ZipArchive
	{
		if (!is_file($path) || (int)filesize($path) > self::MAX_INPUT_BYTES) {
			return null;
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			return null;
		}
		return $zip;
	}
}
