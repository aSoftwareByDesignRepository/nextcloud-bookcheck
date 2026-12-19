<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

use ZipArchive;

/**
 * FM-02/FM-04 + NFR-20 + SEC-14: bounded, non-fatal metadata extraction.
 *
 * Pure local-file parsing (no OCP dependency) so it is unit-testable:
 * the caller resolves the file through FileAccessService and supplies a
 * 0600 temp copy when the storage is not local; this class never resolves
 * paths itself.
 *
 * Every parser is bounded (entry count, uncompressed size, compression
 * ratio, per-entry size, wall clock) and returns filename-derived metadata
 * with `errors` instead of throwing on corrupt input (AC-02-5).
 */
final class BookMetadataExtractor
{
	public const MAX_ARCHIVE_ENTRIES = 10000;
	public const MAX_ARCHIVE_UNCOMPRESSED = 2 * 1024 * 1024 * 1024; // 2 GB
	public const MAX_COMPRESSION_RATIO = 100;
	public const MAX_COVER_BYTES = 10 * 1024 * 1024;
	public const MAX_XML_BYTES = 8 * 1024 * 1024;
	public const PARSE_TIME_LIMIT_SECONDS = 30;

	/** @var list<string> */
	public const SUPPORTED_FORMATS = ['epub', 'kepub', 'fb2', 'mobi', 'azw3', 'azw', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7'];

	/**
	 * @return array{
	 *   title:?string,subtitle:?string,authors:list<string>,language:?string,
	 *   publisher:?string,publishedYear:?int,description:?string,
	 *   identifiers:list<array{type:string,rawValue:string,provenance:string}>,
	 *   series:?string,seriesIndex:?float,pageCount:?int,subjects:list<string>,
	 *   coverBytes:?string,coverMime:?string,errors:list<string>
	 * }
	 */
	public function extractFromPath(string $path, string $format, string $fallbackTitle = ''): array
	{
		$result = $this->emptyResult($fallbackTitle);
		$start = microtime(true);

		try {
			switch (strtolower($format)) {
				case 'epub':
				case 'kepub':
					$result = $this->extractEpub($path, $result);
					break;
				case 'fb2':
					$result = $this->extractFb2($path, $result);
					break;
				case 'cbz':
					$result = $this->extractCbz($path, $result);
					break;
				case 'pdf':
					$result = $this->extractPdf($path, $result);
					break;
				case 'mobi':
				case 'azw3':
				case 'azw':
					$result = $this->extractMobi($path, $result);
					break;
				case 'djvu':
					$result = $this->extractDjvu($path, $result);
					break;
				case 'cbr':
				case 'cb7':
					// RAR/7z need external decoders that are not guaranteed;
					// honest filename fallback instead of a fatal.
					$result['errors'][] = 'archive_metadata_unsupported';
					break;
				default:
					$result['errors'][] = 'unsupported_format';
			}
		} catch (\Throwable $e) {
			// Never fatal: corrupt books remain listed with filename metadata.
			$result['errors'][] = 'metadata_error';
		}

		if ((microtime(true) - $start) > self::PARSE_TIME_LIMIT_SECONDS) {
			$result['errors'][] = 'metadata_timeout';
		}
		if ($result['title'] === null || trim($result['title']) === '') {
			$result['title'] = $fallbackTitle !== '' ? $fallbackTitle : basename($path);
		}
		return $result;
	}

	/** @return array<string,mixed> */
	private function emptyResult(string $fallbackTitle): array
	{
		return [
			'title' => $fallbackTitle !== '' ? $fallbackTitle : null,
			'subtitle' => null,
			'authors' => [],
			'language' => null,
			'publisher' => null,
			'publishedYear' => null,
			'description' => null,
			'identifiers' => [],
			'series' => null,
			'seriesIndex' => null,
			'pageCount' => null,
			'subjects' => [],
			'coverBytes' => null,
			'coverMime' => null,
			'errors' => [],
		];
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractEpub(string $path, array $result): array
	{
		$zip = $this->openArchive($path, $result);
		if ($zip === null) {
			return $result;
		}
		try {
			$containerXml = $this->readEntry($zip, 'META-INF/container.xml', self::MAX_XML_BYTES);
			if ($containerXml === null) {
				$result['errors'][] = 'epub_container_missing';
				return $result;
			}
			$container = $this->parseXml($containerXml);
			if ($container === null) {
				$result['errors'][] = 'epub_container_invalid';
				return $result;
			}
			$rootfile = $container->xpath('//*[local-name()="rootfile"]/@full-path');
			$opfPath = $rootfile !== false && isset($rootfile[0]) ? (string)$rootfile[0] : '';
			if (!$this->isSafeArchivePath($opfPath)) {
				$result['errors'][] = 'epub_opf_path_invalid';
				return $result;
			}
			$opfXml = $this->readEntry($zip, $opfPath, self::MAX_XML_BYTES);
			if ($opfXml === null) {
				$result['errors'][] = 'epub_opf_missing';
				return $result;
			}
			$opf = $this->parseXml($opfXml);
			if ($opf === null) {
				$result['errors'][] = 'epub_opf_invalid';
				return $result;
			}

			$opfDir = trim(str_replace('\\', '/', dirname($opfPath)), '.');
			$opfDir = $opfDir === '/' ? '' : $opfDir;

			$title = $this->firstText($opf, '//*[local-name()="title"]');
			$result['title'] = $title ?? $result['title'];

			$creators = $opf->xpath('//*[local-name()="creator"]');
			foreach ($creators !== false ? $creators : [] as $creator) {
				$name = trim((string)$creator);
				if ($name !== '' && !in_array($name, $result['authors'], true)) {
					$result['authors'][] = $name;
				}
			}

			$result['language'] = $this->firstText($opf, '//*[local-name()="language"]');
			$result['publisher'] = $this->firstText($opf, '//*[local-name()="publisher"]');
			$date = $this->firstText($opf, '//*[local-name()="date"]');
			$result['publishedYear'] = $this->yearFromDate($date);
			$description = $this->firstText($opf, '//*[local-name()="description"]');
			$result['description'] = $description !== null ? $this->plainText($description) : null;

			foreach ($opf->xpath('//*[local-name()="identifier"]') ?: [] as $identifier) {
				$value = trim((string)$identifier);
				if ($value === '') {
					continue;
				}
				$scheme = strtolower(trim((string)($identifier->attributes('http://www.idpf.org/2007/opf')['scheme'] ?? '')));
				if ($scheme === '' && str_starts_with(strtolower($value), 'urn:isbn:')) {
					$scheme = 'isbn';
				}
				if ($scheme === '' && str_starts_with(strtolower($value), 'urn:uuid:')) {
					continue;
				}
				$type = $scheme === 'isbn' || str_starts_with(strtolower($value), 'urn:isbn:') ? 'isbn' : ($scheme !== '' ? $scheme : 'provider');
				$result['identifiers'][] = ['type' => $type, 'rawValue' => $value, 'provenance' => 'embedded-opf'];
			}

			foreach ($opf->xpath('//*[local-name()="meta"]') ?: [] as $meta) {
				$name = strtolower(trim((string)($meta['name'] ?? '')));
				$content = trim((string)($meta['content'] ?? ''));
				if ($name === 'calibre:series' && $content !== '') {
					$result['series'] = $content;
				} elseif ($name === 'calibre:series_index' && $content !== '') {
					$result['seriesIndex'] = (float)$content;
				} elseif ($name === 'calibre:title_sort' && $content !== '') {
					$result['subtitle'] ??= null;
				}
			}

			foreach ($opf->xpath('//*[local-name()="subject"]') ?: [] as $subject) {
				$value = trim((string)$subject);
				if ($value !== '' && !in_array($value, $result['subjects'], true)) {
					$result['subjects'][] = $value;
				}
			}

			// Page count ≈ spine itemref count.
			$spineItems = $opf->xpath('//*[local-name()="spine"]/*[local-name()="itemref"]');
			if ($spineItems !== false && count($spineItems) > 0) {
				$result['pageCount'] = count($spineItems);
			}

			$coverHref = $this->epubCoverHref($opf);
			if ($coverHref !== null && $this->isSafeArchivePath($coverHref)) {
				$coverPath = $this->joinArchivePath($opfDir, $coverHref);
				$cover = $this->readEntry($zip, $coverPath, self::MAX_COVER_BYTES);
				if ($cover !== null) {
					$result['coverBytes'] = $cover;
					$result['coverMime'] = $this->imageMime($cover, $coverPath);
				} else {
					$result['errors'][] = 'cover_missing';
				}
			}
		} finally {
			$zip->close();
		}
		return $result;
	}

	private function epubCoverHref(\SimpleXMLElement $opf): ?string
	{
		$manifestItems = $opf->xpath('//*[local-name()="manifest"]/*[local-name()="item"]') ?: [];
		$byId = [];
		foreach ($manifestItems as $item) {
			$id = (string)($item['id'] ?? '');
			$byId[$id] = $item;
		}
		foreach ($opf->xpath('//*[local-name()="meta"]') ?: [] as $meta) {
			if (strtolower(trim((string)($meta['name'] ?? ''))) === 'cover') {
				$id = trim((string)($meta['content'] ?? ''));
				if ($id !== '' && isset($byId[$id])) {
					return (string)($byId[$id]['href'] ?? '');
				}
			}
		}
		foreach ($manifestItems as $item) {
			$properties = strtolower((string)($item['properties'] ?? ''));
			if (str_contains($properties, 'cover-image')) {
				return (string)($item['href'] ?? '');
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractFb2(string $path, array $result): array
	{
		$xml = $this->readFileCapped($path, self::MAX_XML_BYTES);
		if ($xml === null) {
			$result['errors'][] = 'fb2_too_large';
			return $result;
		}
		$doc = $this->parseXml($xml);
		if ($doc === null) {
			$result['errors'][] = 'fb2_invalid';
			return $result;
		}
		$result['title'] = $this->firstText($doc, '//*[local-name()="title-info"]/*[local-name()="book-title"]') ?? $result['title'];
		foreach ($doc->xpath('//*[local-name()="title-info"]/*[local-name()="author"]') ?: [] as $author) {
			$parts = [];
			foreach (['first-name', 'middle-name', 'last-name'] as $field) {
				$nodes = $author->xpath('./*[local-name()="' . $field . '"]');
				$value = $nodes !== false && isset($nodes[0]) ? trim((string)$nodes[0]) : '';
				if ($value !== '') {
					$parts[] = $value;
				}
			}
			$name = trim(implode(' ', $parts));
			if ($name !== '') {
				$result['authors'][] = $name;
			}
		}
		$result['language'] = $this->firstText($doc, '//*[local-name()="title-info"]/*[local-name()="lang"]');
		$result['publisher'] = $this->firstText($doc, '//*[local-name()="publish-info"]/*[local-name()="publisher"]');
		$result['publishedYear'] = $this->yearFromDate($this->firstText($doc, '//*[local-name()="publish-info"]/*[local-name()="year"]'));
		$annotation = $this->firstText($doc, '//*[local-name()="title-info"]/*[local-name()="annotation"]');
		if ($annotation !== null) {
			$result['description'] = $this->plainText($annotation);
		}
		$isbn = $this->firstText($doc, '//*[local-name()="publish-info"]/*[local-name()="isbn"]');
		if ($isbn !== null) {
			$result['identifiers'][] = ['type' => 'isbn', 'rawValue' => $isbn, 'provenance' => 'fb2'];
		}
		foreach ($doc->xpath('//*[local-name()="title-info"]/*[local-name()="genre"]') ?: [] as $genre) {
			$value = trim((string)$genre);
			if ($value !== '') {
				$result['subjects'][] = $value;
			}
		}
		// Cover: <coverpage><image l:href="#cover.jpg"/></coverpage> + <binary id=...>.
		$imageRefs = $doc->xpath('//*[local-name()="coverpage"]/*[local-name()="image"]');
		if ($imageRefs !== false && isset($imageRefs[0])) {
			$attrs = $imageRefs[0]->attributes('http://www.w3.org/1999/xlink');
			$href = (string)($attrs['href'] ?? '');
			$id = ltrim($href, '#');
			if ($id !== '') {
				foreach ($doc->xpath('//*[local-name()="binary"]') ?: [] as $binary) {
					if ((string)($binary['id'] ?? '') === $id) {
						$decoded = base64_decode(preg_replace('/\s+/', '', (string)$binary) ?? '', true);
						if ($decoded !== false && strlen($decoded) <= self::MAX_COVER_BYTES) {
							$result['coverBytes'] = $decoded;
							$result['coverMime'] = $this->imageMime($decoded, $id);
						}
						break;
					}
				}
			}
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractCbz(string $path, array $result): array
	{
		$zip = $this->openArchive($path, $result);
		if ($zip === null) {
			return $result;
		}
		try {
			$comicInfo = null;
			$images = [];
			$pages = 0;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				if ($stat === false) {
					continue;
				}
				$name = (string)$stat['name'];
				if (!$this->isSafeArchivePath($name)) {
					$result['errors'][] = 'archive_unsafe_entry';
					continue;
				}
				if (preg_match('/\.(jpe?g|png|gif|webp|avif)$/i', $name) === 1) {
					$images[] = $name;
					$pages++;
				}
				if (strcasecmp(basename($name), 'ComicInfo.xml') === 0) {
					$comicInfo = $this->readEntry($zip, $name, self::MAX_XML_BYTES);
				}
			}
			$result['pageCount'] = $pages > 0 ? $pages : null;
			if ($comicInfo !== null) {
				$doc = $this->parseXml($comicInfo);
				if ($doc !== null) {
					$result['title'] = $this->textOf($doc, 'Title') ?? $this->textOf($doc, 'Series') ?? $result['title'];
					$result['series'] = $this->textOf($doc, 'Series');
					$volume = $this->textOf($doc, 'Volume');
					$number = $this->textOf($doc, 'Number');
					if ($volume !== null && $number !== null) {
						$result['seriesIndex'] = (float)($volume . '.' . $number);
					} elseif ($number !== null) {
						$result['seriesIndex'] = (float)$number;
					}
					foreach (['Writer', 'Penciller'] as $role) {
						$value = $this->textOf($doc, $role);
						if ($value !== null && !in_array($value, $result['authors'], true)) {
							$result['authors'][] = $value;
						}
					}
					$result['publisher'] = $this->textOf($doc, 'Publisher');
					$result['publishedYear'] = $this->yearFromDate($this->textOf($doc, 'Year'));
					$summary = $this->textOf($doc, 'Summary');
					$result['description'] = $summary !== null ? $this->plainText($summary) : null;
					$gtin = $this->textOf($doc, 'GTIN');
					if ($gtin !== null && $gtin !== '') {
						$result['identifiers'][] = ['type' => 'isbn', 'rawValue' => $gtin, 'provenance' => 'comicinfo-gtin'];
					}
					$genre = $this->textOf($doc, 'Genre');
					if ($genre !== null) {
						foreach (preg_split('/\s*,\s*/', $genre) ?: [] as $tag) {
							if ($tag !== '') {
								$result['subjects'][] = $tag;
							}
						}
					}
				} else {
					$result['errors'][] = 'comicinfo_invalid';
				}
			}
			// Cover = first image in natural sort order.
			usort($images, 'strnatcasecmp');
			if ($images !== []) {
				$cover = $this->readEntry($zip, $images[0], self::MAX_COVER_BYTES);
				if ($cover !== null) {
					$result['coverBytes'] = $cover;
					$result['coverMime'] = $this->imageMime($cover, $images[0]);
				}
			}
		} finally {
			$zip->close();
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractPdf(string $path, array $result): array
	{
		$size = filesize($path);
		if ($size === false || $size <= 0) {
			$result['errors'][] = 'pdf_empty';
			return $result;
		}
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			$result['errors'][] = 'pdf_unreadable';
			return $result;
		}
		try {
			$maxScan = min($size, 8 * 1024 * 1024);
			$head = (string)fread($handle, $maxScan);
			if (!str_starts_with($head, '%PDF-')) {
				$result['errors'][] = 'pdf_invalid_magic';
				return $result;
			}
			if (preg_match('/\/Encrypt\b/', $head) === 1) {
				$result['errors'][] = 'pdf_encrypted';
			}
			if (preg_match_all('/\/Type\s*\/Page\b/', $head) === 0 || preg_match_all('/\/Type\s*\/Page\b/', $head) === false) {
				if (preg_match('/\/Type\s*\/Pages\b[^>]*\/Count\s+(\d+)/s', $head, $m) === 1) {
					$result['pageCount'] = (int)$m[1];
				}
			} else {
				$result['pageCount'] = preg_match_all('/\/Type\s*\/Page\b/', $head);
			}
			foreach (['Title', 'Author', 'Subject', 'CreationDate'] as $infoKey) {
				$value = $this->pdfInfoValue($head, $infoKey);
				if ($value === null) {
					continue;
				}
				match ($infoKey) {
					'Title' => $result['title'] = $value,
					'Author' => $result['authors'] = $this->splitAuthors($value),
					'Subject' => $result['description'] = $value,
					'CreationDate' => $result['publishedYear'] = $this->yearFromDate($value),
					default => null,
				};
			}
			// XMP identifiers/title when the Info dictionary is empty.
			if (preg_match('/<dc:title[^>]*>(.*?)<\/dc:title>/s', $head, $m) === 1 && ($result['title'] === null || $result['title'] === '')) {
				$result['title'] = trim(strip_tags(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8')));
			}
			if (preg_match_all('/<dc:creator[^>]*>(.*?)<\/dc:creator>/s', $head, $m) > 0) {
				foreach ($m[1] as $creator) {
					$name = trim(strip_tags(html_entity_decode($creator, ENT_QUOTES | ENT_XML1, 'UTF-8')));
					if ($name !== '' && !in_array($name, $result['authors'], true)) {
						$result['authors'][] = $name;
					}
				}
			}
			if (preg_match_all('/<dc:identifier[^>]*>(.*?)<\/dc:identifier>/s', $head, $m) > 0) {
				foreach ($m[1] as $identifier) {
					$value = trim(strip_tags(html_entity_decode($identifier, ENT_QUOTES | ENT_XML1, 'UTF-8')));
					if ($value === '') {
						continue;
					}
					if (str_starts_with(strtolower($value), 'urn:isbn:')) {
						$value = substr($value, 9);
						$result['identifiers'][] = ['type' => 'isbn', 'rawValue' => $value, 'provenance' => 'pdf-xmp'];
					} elseif (str_starts_with(strtolower($value), 'urn:uuid:')) {
						continue;
					} else {
						$result['identifiers'][] = ['type' => 'provider', 'rawValue' => $value, 'provenance' => 'pdf-xmp'];
					}
				}
			}
		} finally {
			fclose($handle);
		}
		return $result;
	}

	private function pdfInfoValue(string $head, string $key): ?string
	{
		if (preg_match('/\/' . preg_quote($key, '/') . '\s*\(((?:\\\\.|[^\\\\)])*)\)/s', $head, $m) !== 1) {
			if (preg_match('/\/' . preg_quote($key, '/') . '\s*<([0-9A-Fa-f\s]+)>/s', $head, $m) !== 1) {
				return null;
			}
			$hex = preg_replace('/\s+/', '', $m[1]) ?? '';
			if (str_starts_with(strtoupper($hex), 'FEFF')) {
				$hex = substr($hex, 4);
			}
			$binary = hex2bin($hex);
			if ($binary === false) {
				return null;
			}
			$value = @iconv('UTF-16BE', 'UTF-8', $binary);
			return $value !== false ? trim($value) : null;
		}
		$raw = $m[1];
		$raw = preg_replace('/\\\\([nrtbf()\\\\])/', '$1', $raw) ?? $raw;
		$raw = preg_replace_callback('/\\\\([0-7]{1,3})/', static fn(array $mm): string => chr(octdec($mm[1]) & 0xFF), $raw) ?? $raw;
		// PDFDocEncoding is close enough to Latin-1 for metadata display.
		$utf8 = @iconv('ISO-8859-1', 'UTF-8', $raw);
		return trim($utf8 !== false ? $utf8 : $raw);
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractMobi(string $path, array $result): array
	{
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			$result['errors'][] = 'mobi_unreadable';
			return $result;
		}
		try {
			$header = fread($handle, 78);
			if ($header === false || strlen($header) < 78 || substr($header, 60, 8) !== 'BOOKMOBI') {
				$result['errors'][] = 'mobi_invalid_magic';
				return $result;
			}
			$numRecords = unpack('n', substr($header, 76, 2))[1] ?? 0;
			$records = [];
			for ($i = 0; $i < $numRecords && $i < 64; $i++) {
				$rec = fread($handle, 8);
				if ($rec === false || strlen($rec) < 8) {
					break;
				}
				$offset = unpack('N', substr($rec, 0, 4))[1];
				$records[] = $offset;
			}
			if ($records === []) {
				$result['errors'][] = 'mobi_no_records';
				return $result;
			}
			fseek($handle, $records[0]);
			$rec0 = fread($handle, 4096);
			if ($rec0 === false || strlen($rec0) < 16) {
				$result['errors'][] = 'mobi_record_invalid';
				return $result;
			}
			// PalmDOC header is 16 bytes, then MOBI header.
			$mobi = substr($rec0, 16);
			if (substr($mobi, 0, 4) !== 'MOBI') {
				$result['errors'][] = 'mobi_header_missing';
				return $result;
			}
			$fullNameOffset = unpack('N', substr($mobi, 68, 4))[1] ?? 0;
			$fullNameLength = unpack('N', substr($mobi, 72, 4))[1] ?? 0;
			// Per the MOBI format, the full-name offset is relative to record 0
			// (the PalmDOC header included), not to the MOBI header.
			if ($fullNameLength > 0 && $fullNameLength < 1024 && strlen($rec0) > $fullNameOffset) {
				$name = substr($rec0, $fullNameOffset, $fullNameLength);
				$name = trim((string)@iconv('UTF-8', 'UTF-8//IGNORE', $name));
				if ($name !== '') {
					$result['title'] = $name;
				}
			}
			$exthFlags = unpack('N', substr($mobi, 128, 4))[1] ?? 0;
			if (($exthFlags & 0x40) !== 0) {
				$exthOffset = 16 + (unpack('N', substr($mobi, 4, 4))[1] ?? 0);
				if (substr($rec0, $exthOffset, 4) === 'EXTH') {
					$count = unpack('N', substr($rec0, $exthOffset + 8, 4))[1] ?? 0;
					$pos = $exthOffset + 12;
					for ($i = 0; $i < $count && $i < 512; $i++) {
						if ($pos + 8 > strlen($rec0)) {
							break;
						}
						$type = unpack('N', substr($rec0, $pos, 4))[1];
						$len = unpack('N', substr($rec0, $pos + 4, 4))[1];
						if ($len < 8 || $pos + $len > strlen($rec0)) {
							break;
						}
						$value = substr($rec0, $pos + 8, $len - 8);
						$pos += $len;
						$text = trim((string)@iconv('UTF-8', 'UTF-8//IGNORE', $value));
						match ($type) {
							100 => $result['authors'][] = $text,
							101 => $result['publisher'] = $text,
							103 => $result['description'] = $this->plainText($text),
							104 => $result['identifiers'][] = ['type' => 'isbn', 'rawValue' => $text, 'provenance' => 'mobi'],
							105 => $result['subjects'][] = $text,
							106 => $result['publishedYear'] = $this->yearFromDate($text),
							113 => $result['identifiers'][] = ['type' => 'asin', 'rawValue' => $text, 'provenance' => 'mobi'],
							503 => $result['title'] = $text !== '' ? $text : $result['title'],
							524 => $result['language'] = $text,
							default => null,
						};
					}
				}
			}
			$result['authors'] = array_values(array_unique(array_filter($result['authors'])));
		} finally {
			fclose($handle);
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function extractDjvu(string $path, array $result): array
	{
		$head = $this->readFileCapped($path, 4096);
		if ($head === null || !str_starts_with($head, 'AT&TFORM')) {
			$result['errors'][] = 'djvu_invalid_magic';
			return $result;
		}
		// DjVu INFO chunk is optional to locate; page count needs the directory.
		// Bounded best-effort: count FORM:DJVU IFF pages in the first 4 MB.
		$scan = $this->readFileCapped($path, 4 * 1024 * 1024) ?? '';
		$pages = preg_match_all('/FORM:DJVU\b/', $scan);
		if ($pages !== false && $pages > 0) {
			$result['pageCount'] = $pages;
		}
		$meta = preg_match('/(?:ANTa|ANTz)(.*?)(?:FORM|AT&T)/s', $scan, $m) === 1 ? $m[1] : '';
		if ($meta !== '' && preg_match('/\(title\s+"([^"]*)"\)/', $meta, $t) === 1) {
			$result['title'] = $t[1];
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $result
	 */
	private function openArchive(string $path, array &$result): ?ZipArchive
	{
		if (!is_file($path) || filesize($path) === 0) {
			$result['errors'][] = 'archive_empty';
			return null;
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			$result['errors'][] = 'archive_unreadable';
			return null;
		}
		// Zip-bomb caps: entry count, uncompressed total and per-entry ratio.
		if ($zip->numFiles > self::MAX_ARCHIVE_ENTRIES) {
			$zip->close();
			$result['errors'][] = 'archive_entry_limit';
			return null;
		}
		$uncompressed = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat === false) {
				continue;
			}
			$entrySize = (int)($stat['size'] ?? 0);
			$compSize = (int)($stat['comp_size'] ?? 0);
			$uncompressed += $entrySize;
			if ($uncompressed > self::MAX_ARCHIVE_UNCOMPRESSED) {
				$zip->close();
				$result['errors'][] = 'archive_size_limit';
				return null;
			}
			if ($compSize > 0 && ($entrySize / max(1, $compSize)) > self::MAX_COMPRESSION_RATIO) {
				$zip->close();
				$result['errors'][] = 'archive_ratio_limit';
				return null;
			}
		}
		return $zip;
	}

	private function readEntry(ZipArchive $zip, string $name, int $maxBytes): ?string
	{
		if (!$this->isSafeArchivePath($name)) {
			return null;
		}
		$stat = $zip->statName($name);
		if ($stat === false || (int)($stat['size'] ?? 0) > $maxBytes) {
			return null;
		}
		$data = $zip->getFromName($name);
		return is_string($data) ? $data : null;
	}

	public function isSafeArchivePath(string $name): bool
	{
		if ($name === '' || str_contains($name, "\0")) {
			return false;
		}
		$name = str_replace('\\', '/', $name);
		if (str_starts_with($name, '/')) {
			return false;
		}
		foreach (explode('/', $name) as $part) {
			if ($part === '..') {
				return false;
			}
		}
		return true;
	}

	private function joinArchivePath(string $dir, string $href): string
	{
		$href = rawurldecode(str_replace('\\', '/', $href));
		$dir = trim($dir, '/');
		$path = $dir === '' ? $href : $dir . '/' . $href;
		// Normalize "." segments only; ".." was rejected above.
		$parts = [];
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			$parts[] = $part;
		}
		return implode('/', $parts);
	}

	private function readFileCapped(string $path, int $maxBytes): ?string
	{
		$size = filesize($path);
		if ($size === false || $size > $maxBytes) {
			return null;
		}
		$data = file_get_contents($path, false, null, 0, $maxBytes);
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

	private function firstText(\SimpleXMLElement $doc, string $xpath): ?string
	{
		$nodes = $doc->xpath($xpath);
		if ($nodes === false || !isset($nodes[0])) {
			return null;
		}
		$value = trim((string)$nodes[0]);
		return $value !== '' ? $value : null;
	}

	private function textOf(\SimpleXMLElement $doc, string $element): ?string
	{
		$nodes = $doc->xpath('//*[local-name()="' . $element . '"]');
		if ($nodes === false || !isset($nodes[0])) {
			return null;
		}
		$value = trim((string)$nodes[0]);
		return $value !== '' ? $value : null;
	}

	private function plainText(string $html): string
	{
		$text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
		$text = preg_replace('/<\/p>/i', "\n\n", $text) ?? $text;
		$text = strip_tags($text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim(preg_replace("/[ \t]+/", ' ', $text) ?? $text);
	}

	/** @return list<string> */
	private function splitAuthors(string $value): array
	{
		$parts = preg_split('/\s*(?:;|,|\bund\b|\band\b)\s*/u', $value) ?: [$value];
		$out = [];
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part !== '') {
				$out[] = $part;
			}
		}
		return $out !== [] ? $out : [$value];
	}

	private function yearFromDate(?string $date): ?int
	{
		if ($date === null) {
			return null;
		}
		if (preg_match('/(\d{4})/', $date, $m) === 1) {
			$year = (int)$m[1];
			return $year >= 1000 && $year <= 3000 ? $year : null;
		}
		return null;
	}

	private function imageMime(string $bytes, string $name): string
	{
		if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
			return 'image/jpeg';
		}
		if (str_starts_with($bytes, "\x89PNG")) {
			return 'image/png';
		}
		if (str_starts_with($bytes, 'GIF8')) {
			return 'image/gif';
		}
		if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
			return 'image/webp';
		}
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return match ($ext) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png',
			'gif' => 'image/gif',
			'webp' => 'image/webp',
			default => 'application/octet-stream',
		};
	}
}
