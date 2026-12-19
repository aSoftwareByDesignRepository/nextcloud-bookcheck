<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Util\BookMetadataExtractor;
use OCP\Files\File;
use ZipArchive;

/**
 * FM-05 (server-side reading path): TOC and sanitized chapter extraction for
 * EPUB/KEPUB/FB2-less reflowable EPUB-family books.
 *
 * Security (INV-6 / SEC-32): book content is parsed with no network and
 * rendered in a sandboxed, script-less iframe. Scripts, styles, forms,
 * embeds, event handlers and every external reference are removed; images
 * are inlined as data: URIs so no book-controlled request can leave the
 * app. Hrefs are validated against the OPF manifest before any zip read.
 *
 * DEVIATION (recorded in the matrix): the spec assigns foliate-js as the
 * rendering engine; this server-rendered chapter reader is the minimal safe
 * alternative until the pinned foliate-js assets are vendored.
 */
class EpubReaderService implements ReflowableReader
{
	public const MAX_CHAPTER_BYTES = 8 * 1024 * 1024;
	public const MAX_TOC_ENTRIES = 2000;

	public function __construct(
		private BookService $books,
		private FileAccessService $files,
		private ChapterSanitizer $sanitizer,
	) {
	}

	/**
	 * @return array{href:string,label:string,level:int,spineIndex:int}
	 */
	public function toc(string $userId, int $bookId): array
	{
		[$zip, $opf, $opfDir] = $this->openBook($userId, $bookId);
		try {
			$manifest = $this->manifest($opf, $opfDir);
			$spine = $this->spine($opf, $manifest);

			$entries = $this->tocFromNav($zip, $opf, $opfDir, $manifest);
			if ($entries === []) {
				$entries = $this->tocFromNcx($zip, $opf, $opfDir, $manifest);
			}
			if ($entries === []) {
				// No TOC document: fall back to the spine.
				foreach ($spine as $index => $item) {
					$entries[] = ['href' => $item['href'], 'label' => basename($item['href']), 'level' => 0, 'spineIndex' => $index];
				}
			}
			$spineIndexByHref = [];
			foreach ($spine as $index => $item) {
				$spineIndexByHref[$item['href']] = $index;
			}
			foreach ($entries as $i => $entry) {
				$entries[$i]['spineIndex'] = $spineIndexByHref[$entry['href']] ?? -1;
			}
			usort($entries, static fn(array $a, array $b): int => ($a['spineIndex'] < 0 ? PHP_INT_MAX : $a['spineIndex']) <=> ($b['spineIndex'] < 0 ? PHP_INT_MAX : $b['spineIndex']));
			return array_slice($entries, 0, self::MAX_TOC_ENTRIES);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Sanitized chapter HTML plus reading metadata.
	 *
	 * @return array{href:string,html:string,nextHref:?string,prevHref:?string,progression:float}
	 */
	public function chapter(string $userId, int $bookId, string $href, string $theme = 'light', int $fontSize = 18, float $lineHeight = 1.6, string $fontFamily = 'serif', bool $justify = false): array
	{
		[$zip, $opf, $opfDir] = $this->openBook($userId, $bookId);
		try {
			$manifest = $this->manifest($opf, $opfDir);
			$spine = $this->spine($opf, $manifest);
			$href = $this->normalizeAbsoluteHref($href);
			if (!isset($manifest[$href])) {
				throw new NotFoundException();
			}
			$spineIndex = null;
			foreach ($spine as $index => $item) {
				if ($item['href'] === $href) {
					$spineIndex = $index;
					break;
				}
			}
			if ($spineIndex === null) {
				throw new NotFoundException();
			}

			$raw = $this->readEntryCapped($zip, $href, self::MAX_CHAPTER_BYTES);
			if ($raw === null) {
				throw new NotFoundException();
			}
			$html = $this->sanitize($raw, $href, $zip, $manifest, $theme, $fontSize, $lineHeight, $fontFamily, $justify);

			$prev = $spine[$spineIndex - 1]['href'] ?? null;
			$next = $spine[$spineIndex + 1]['href'] ?? null;
			$progression = count($spine) > 1 ? $spineIndex / (count($spine) - 1) : 0.0;
			return [
				'href' => $href,
				'html' => $html,
				'nextHref' => $next,
				'prevHref' => $prev,
				'progression' => round($progression, 4),
			];
		} finally {
			$zip->close();
		}
	}

	/**
	 * @return array{0:ZipArchive,1:\SimpleXMLElement,2:string}
	 */
	private function openBook(string $userId, int $bookId): array
	{
		[$book, $file] = $this->books->resolveReadableBookFile($userId, $bookId);
		if (!in_array((string)$book['format'], ['epub', 'kepub'], true)) {
			throw new NotFoundException();
		}
		$zip = $this->files->withLocalCopy($file, function (string $path): ?ZipArchive {
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::RDONLY) !== true) {
				return null;
			}
			if ($zip->numFiles > BookMetadataExtractor::MAX_ARCHIVE_ENTRIES) {
				$zip->close();
				return null;
			}
			return $zip;
		}, 512 * 1024 * 1024);
		if (!$zip instanceof ZipArchive) {
			throw new NotFoundException();
		}

		$containerXml = $this->readEntryCapped($zip, 'META-INF/container.xml', 1024 * 1024);
		$container = $containerXml !== null ? $this->parseXml($containerXml) : null;
		if ($container === null) {
			$zip->close();
			throw new NotFoundException();
		}
		$rootfiles = $container->xpath('//*[local-name()="rootfile"]/@full-path');
		$opfPath = $rootfiles !== false && isset($rootfiles[0]) ? (string)$rootfiles[0] : '';
		$extractor = new BookMetadataExtractor();
		if (!$extractor->isSafeArchivePath($opfPath)) {
			$zip->close();
			throw new NotFoundException();
		}
		$opfXml = $this->readEntryCapped($zip, $opfPath, 8 * 1024 * 1024);
		$opf = $opfXml !== null ? $this->parseXml($opfXml) : null;
		if ($opf === null) {
			$zip->close();
			throw new NotFoundException();
		}
		$opfDir = trim(str_replace('\\', '/', dirname($opfPath)), '.');
		$opfDir = $opfDir === '/' ? '' : $opfDir;
		return [$zip, $opf, $opfDir];
	}

	/**
	 * manifest id => {href, mediaType, properties}
	 *
	 * @return array<string,array{href:string,mediaType:string,properties:string,id:string}>
	 */
	private function manifest(\SimpleXMLElement $opf, string $opfDir): array
	{
		$manifest = [];
		foreach ($opf->xpath('//*[local-name()="manifest"]/*[local-name()="item"]') ?: [] as $item) {
			$href = $this->normalizeHref((string)($item['href'] ?? ''), $opfDir);
			if ($href === '') {
				continue;
			}
			$manifest[$href] = [
				'href' => $href,
				'mediaType' => strtolower((string)($item['media-type'] ?? '')),
				'properties' => strtolower((string)($item['properties'] ?? '')),
				'id' => (string)($item['id'] ?? ''),
			];
		}
		return $manifest;
	}

	/**
	 * @param array<string,mixed> $manifest
	 * @return list<array{href:string,id:string}>
	 */
	private function spine(\SimpleXMLElement $opf, array $manifest): array
	{
		$byId = [];
		foreach ($manifest as $item) {
			$byId[$item['id']] = $item;
		}
		$spine = [];
		foreach ($opf->xpath('//*[local-name()="spine"]/*[local-name()="itemref"]') ?: [] as $itemref) {
			$id = (string)($itemref['idref'] ?? '');
			if (isset($byId[$id])) {
				$spine[] = ['href' => $byId[$id]['href'], 'id' => $id];
			}
		}
		return $spine;
	}

	/**
	 * @param array<string,mixed> $manifest
	 * @return list<array{href:string,label:string,level:int,spineIndex:int}>
	 */
	private function tocFromNav(ZipArchive $zip, \SimpleXMLElement $opf, string $opfDir, array $manifest): array
	{
		foreach ($manifest as $item) {
			if (!str_contains($item['properties'], 'nav')) {
				continue;
			}
			$xml = $this->readEntryCapped($zip, $item['href'], 4 * 1024 * 1024);
			$doc = $xml !== null ? $this->parseXml($xml) : null;
			if ($doc === null) {
				return [];
			}
			$navs = $doc->xpath('//*[local-name()="nav"][@*[local-name()="type"]="toc"]');
			$nav = $navs !== false && isset($navs[0]) ? $navs[0] : ($doc->xpath('//*[local-name()="nav"]')[0] ?? null);
			if ($nav === null) {
				return [];
			}
			$entries = [];
			$this->walkNavList($nav, $opfDir, dirname($item['href']), $entries, 0);
			return $entries;
		}
		return [];
	}

	/**
	 * @param list<array{href:string,label:string,level:int,spineIndex:int}> $entries
	 */
	private function walkNavList(\SimpleXMLElement $node, string $opfDir, string $baseDir, array &$entries, int $level): void
	{
		if ($level > 6 || count($entries) >= self::MAX_TOC_ENTRIES) {
			return;
		}
		foreach ($node->xpath('./*[local-name()="ol"]/*[local-name()="li"]') ?: [] as $li) {
			$anchor = $li->xpath('./*[local-name()="a"]');
			if ($anchor !== false && isset($anchor[0])) {
				$href = (string)($anchor[0]['href'] ?? '');
				$label = trim((string)$anchor[0]);
				$normalized = $this->normalizeHref($href, $baseDir !== '' ? $baseDir : $opfDir);
				if ($normalized !== '' && $label !== '') {
					$entries[] = ['href' => explode('#', $normalized)[0], 'label' => $label, 'level' => $level, 'spineIndex' => -1];
				}
			}
			$this->walkNavList($li, $opfDir, $baseDir, $entries, $level + 1);
		}
	}

	/**
	 * @param array<string,mixed> $manifest
	 * @return list<array{href:string,label:string,level:int,spineIndex:int}>
	 */
	private function tocFromNcx(ZipArchive $zip, \SimpleXMLElement $opf, string $opfDir, array $manifest): array
	{
		$ncxPath = null;
		foreach ($manifest as $item) {
			if ($item['mediaType'] === 'application/x-dtbncx+xml') {
				$ncxPath = $item['href'];
				break;
			}
		}
		if ($ncxPath === null) {
			return [];
		}
		$xml = $this->readEntryCapped($zip, $ncxPath, 8 * 1024 * 1024);
		$doc = $xml !== null ? $this->parseXml($xml) : null;
		if ($doc === null) {
			return [];
		}
		$entries = [];
		$this->walkNcx($doc, dirname($ncxPath), $entries, 0);
		return $entries;
	}

	/** @param list<array{href:string,label:string,level:int,spineIndex:int}> $entries */
	private function walkNcx(\SimpleXMLElement $node, string $baseDir, array &$entries, int $level): void
	{
		if ($level > 6 || count($entries) >= self::MAX_TOC_ENTRIES) {
			return;
		}
		foreach ($node->xpath('./*[local-name()="navPoint"]') ?: [] as $navPoint) {
			$labelNodes = $navPoint->xpath('./*[local-name()="navLabel"]/*[local-name()="text"]');
			$contentNodes = $navPoint->xpath('./*[local-name()="content"]');
			$label = $labelNodes !== false && isset($labelNodes[0]) ? trim((string)$labelNodes[0]) : '';
			$src = $contentNodes !== false && isset($contentNodes[0]) ? (string)($contentNodes[0]['src'] ?? '') : '';
			$href = $this->normalizeHref($src, $baseDir);
			if ($href !== '' && $label !== '') {
				$entries[] = ['href' => explode('#', $href)[0], 'label' => $label, 'level' => $level, 'spineIndex' => -1];
			}
			$this->walkNcx($navPoint, $baseDir, $entries, $level + 1);
		}
	}

	/**
	 * Strip everything executable or externally fetchable; inline allowed
	 * images as data: URIs through the shared chapter sanitizer.
	 *
	 * @param array<string,mixed> $manifest
	 */
	private function sanitize(string $xhtml, string $baseHref, ZipArchive $zip, array $manifest, string $theme = 'light', int $fontSize = 18, float $lineHeight = 1.6, string $fontFamily = 'serif', bool $justify = false): string
	{
		$baseDir = dirname($baseHref);
		$baseDir = $baseDir === '.' ? '' : $baseDir;
		return $this->sanitizer->sanitize(
			$xhtml,
			function (string $src) use ($zip, $manifest, $baseDir): ?array {
				$resolved = $this->normalizeHref($src, $baseDir);
				$item = $resolved !== '' ? ($manifest[$resolved] ?? null) : null;
				if ($item === null || !str_starts_with((string)$item['mediaType'], 'image/')) {
					return null;
				}
				$bytes = $this->readEntryCapped($zip, $resolved, ChapterSanitizer::MAX_IMAGE_BYTES);
				return $bytes === null ? null : ['bytes' => $bytes, 'mime' => (string)$item['mediaType']];
			},
			$theme,
			$fontSize,
			$lineHeight,
			$fontFamily,
			$justify,
		);
	}

	/**
	 * Normalize a client-supplied archive-relative href. Never accepts a
	 * scheme, absolute path, NUL or traversal.
	 */
	private function normalizeAbsoluteHref(string $href): string
	{
		$href = rawurldecode(trim(str_replace('\\', '/', $href)));
		if ($href === '' || str_contains($href, "\0") || str_starts_with($href, '/')
			|| preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) === 1) {
			return '';
		}
		$href = explode('#', $href)[0];
		$parts = [];
		foreach (explode('/', $href) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			if ($part === '..') {
				return '';
			}
			$parts[] = $part;
		}
		return implode('/', $parts);
	}

	private function normalizeHref(string $href, string $baseDir): string
	{
		$href = rawurldecode(trim(str_replace('\\', '/', $href)));
		if ($href === '' || str_contains($href, "\0") || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) === 1) {
			return '';
		}
		$href = explode('#', $href)[0];
		if ($href === '') {
			return '';
		}
		$path = str_starts_with($href, '/') ? ltrim($href, '/') : ($baseDir !== '' ? $baseDir . '/' . $href : $href);
		$parts = [];
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			if ($part === '..') {
				array_pop($parts);
				continue;
			}
			$parts[] = $part;
		}
		return implode('/', $parts);
	}

	private function readEntryCapped(ZipArchive $zip, string $name, int $maxBytes): ?string
	{
		$stat = $zip->statName($name);
		if ($stat === false || (int)($stat['size'] ?? 0) > $maxBytes) {
			return null;
		}
		$data = $zip->getFromName($name);
		return is_string($data) ? $data : null;
	}

	private function parseXml(string $xml): ?\SimpleXMLElement
	{
		$previous = libxml_use_internal_errors(true);
		try {
			$doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			return $doc === false ? null : $doc;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}
}
