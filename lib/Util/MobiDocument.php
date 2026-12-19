<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * Minimal, bounded MOBI/AZW (Mobipocket KF7) document reader.
 *
 * Parses the PalmDB container, decompresses the PalmDOC text stream and maps
 * embedded image records. It never trusts record offsets, never reads past
 * the file, and refuses DRM-encrypted or KF8-only files with a stable reason
 * code instead of producing garbage.
 *
 * Pure PHP: no I/O, no Nextcloud dependencies, unit-testable.
 */
final class MobiDocument
{
	public const MAX_FILE_BYTES = 64 * 1024 * 1024;
	public const MAX_TEXT_BYTES = 64 * 1024 * 1024;
	public const MAX_PARTS = 2000;
	public const MAX_IMAGES = 300;
	public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

	private const COMPRESSION_NONE = 1;
	private const COMPRESSION_PALMDOC = 2;
	private const COMPRESSION_HUFFCDIC = 17480;

	/** @var list<string> */
	private array $records = [];

	private int $compression = 0;
	private int $textLength = 0;
	private int $textRecordCount = 0;
	private int $encryption = 0;
	private int $encoding = 1252;
	private int $fileVersion = 0;
	private int $firstImageRecord = 0;

	private string $title = '';
	private string $html = '';

	/** @var list<string>|null */
	private ?array $partsCache = null;

	/** @var array<int,array{bytes:string,mime:string}> recindex => image */
	private array $images = [];

	/**
	 * @throws \InvalidArgumentException with 'too_large'|'not_mobi'|'corrupt'|'drm'|'kf8_unsupported'|'compression_unsupported'
	 */
	public static function open(string $bytes): self
	{
		if (strlen($bytes) > self::MAX_FILE_BYTES) {
			throw new \InvalidArgumentException('too_large');
		}
		$doc = new self();
		$doc->parseContainer($bytes);
		$doc->parseHeader();
		$doc->parseText();
		$doc->parseImages();
		return $doc;
	}

	public function title(): string
	{
		return $this->title;
	}

	/** @return list<array{href:string,label:string,level:int}> */
	public function toc(): array
	{
		$parts = $this->parts();
		$out = [];
		foreach ($parts as $index => $part) {
			$out[] = [
				'href' => 'part-' . ($index + 1) . '.xhtml',
				'label' => $this->labelFor($part, $index),
				'level' => 0,
			];
		}
		return $out;
	}

	/**
	 * @return array{href:string,html:string,nextHref:?string,prevHref:?string,progression:float}
	 * @throws \InvalidArgumentException on an unknown href
	 */
	public function chapter(string $href): array
	{
		$parts = $this->parts();
		$index = null;
		foreach ($parts as $i => $part) {
			if ('part-' . ($i + 1) . '.xhtml' === $href) {
				$index = $i;
				break;
			}
		}
		if ($index === null) {
			throw new \InvalidArgumentException('not_found');
		}
		$count = count($parts);
		return [
			'href' => $href,
			'html' => $parts[$index],
			'nextHref' => $index + 1 < $count ? 'part-' . ($index + 2) . '.xhtml' : null,
			'prevHref' => $index > 0 ? 'part-' . $index . '.xhtml' : null,
			'progression' => $count > 1 ? round($index / ($count - 1), 4) : 0.0,
		];
	}

	/** @return array<int,array{bytes:string,mime:string}> */
	public function images(): array
	{
		return $this->images;
	}

	/**
	 * Resolve an `<img src="mobi-image-N">` reference rewritten by parts().
	 *
	 * @return array{bytes:string,mime:string}|null
	 */
	public function image(int $index): ?array
	{
		return $this->images[$index] ?? null;
	}

	/* ---------------- container ---------------- */

	private function parseContainer(string $bytes): void
	{
		$length = strlen($bytes);
		if ($length < 86 || substr($bytes, 60, 8) !== 'BOOKMOBI') {
			throw new \InvalidArgumentException('not_mobi');
		}
		$count = unpack('n', substr($bytes, 76, 2))[1] ?? 0;
		if ($count < 1 || 78 + $count * 8 > $length) {
			throw new \InvalidArgumentException('corrupt');
		}
		$offsets = [];
		for ($i = 0; $i < $count; $i++) {
			$offset = unpack('N', substr($bytes, 78 + $i * 8, 4))[1] ?? 0;
			if ($offset < 86 || $offset > $length) {
				throw new \InvalidArgumentException('corrupt');
			}
			if ($offsets !== [] && $offset < $offsets[count($offsets) - 1]) {
				throw new \InvalidArgumentException('corrupt');
			}
			$offsets[] = $offset;
		}
		$this->records = [];
		for ($i = 0; $i < $count; $i++) {
			$start = $offsets[$i];
			$end = $i + 1 < $count ? $offsets[$i + 1] : $length;
			$this->records[] = substr($bytes, $start, $end - $start);
		}
	}

	/* ---------------- header ---------------- */

	private function parseHeader(): void
	{
		$r0 = $this->records[0] ?? '';
		if (strlen($r0) < 24) {
			throw new \InvalidArgumentException('corrupt');
		}
		$this->compression = unpack('n', substr($r0, 0, 2))[1] ?? 0;
		$this->textLength = unpack('N', substr($r0, 4, 4))[1] ?? 0;
		$this->textRecordCount = unpack('n', substr($r0, 8, 2))[1] ?? 0;
		$this->encryption = unpack('n', substr($r0, 12, 2))[1] ?? 0;
		if ($this->encryption !== 0) {
			throw new \InvalidArgumentException('drm');
		}
		if (substr($r0, 16, 4) !== 'MOBI') {
			throw new \InvalidArgumentException('not_mobi');
		}
		$mobiLength = unpack('N', substr($r0, 20, 4))[1] ?? 0;
		$this->encoding = unpack('N', substr($r0, 28, 4))[1] ?? 1252;
		$this->fileVersion = unpack('N', substr($r0, 36, 4))[1] ?? 0;
		if ($mobiLength < 100 || 16 + $mobiLength > strlen($r0)) {
			throw new \InvalidArgumentException('corrupt');
		}
		if ($this->fileVersion >= 8) {
			// KF8-only body: the text lives in FDST flows with skeleton parts.
			throw new \InvalidArgumentException('kf8_unsupported');
		}
		$this->firstImageRecord = unpack('N', substr($r0, 16 + 92, 4))[1] ?? 0;
		$titleOffset = unpack('N', substr($r0, 16 + 68, 4))[1] ?? 0;
		$titleLength = unpack('N', substr($r0, 16 + 72, 4))[1] ?? 0;
		if ($titleLength > 0 && $titleOffset + $titleLength <= strlen($r0)) {
			$this->title = $this->toUtf8(substr($r0, $titleOffset, $titleLength));
		}
		if ($this->textRecordCount < 1 || 1 + $this->textRecordCount > count($this->records)) {
			throw new \InvalidArgumentException('corrupt');
		}
	}

	/* ---------------- text ---------------- */

	private function parseText(): void
	{
		$text = '';
		for ($i = 0; $i < $this->textRecordCount; $i++) {
			$record = $this->records[1 + $i] ?? '';
			if ($record === '') {
				continue;
			}
			$chunk = match ($this->compression) {
				self::COMPRESSION_NONE => $record,
				self::COMPRESSION_PALMDOC => PalmDoc::decompress($record),
				self::COMPRESSION_HUFFCDIC => throw new \InvalidArgumentException('compression_unsupported'),
				default => throw new \InvalidArgumentException('compression_unsupported'),
			};
			$text .= $chunk;
			if (strlen($text) > self::MAX_TEXT_BYTES) {
				$text = substr($text, 0, self::MAX_TEXT_BYTES);
				break;
			}
		}
		if ($this->textLength > 0 && $this->textLength < strlen($text)) {
			$text = substr($text, 0, $this->textLength);
		}
		if (trim($text) === '') {
			throw new \InvalidArgumentException('corrupt');
		}
		$this->html = $this->toUtf8($text);
	}

	private function toUtf8(string $text): string
	{
		if ($this->encoding === 65001) {
			return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
		}
		if ($this->encoding === 1252 || $this->encoding === 0) {
			return mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
		}
		// Unknown code page: only trust it when it already is valid UTF-8.
		return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
	}

	/* ---------------- images ---------------- */

	private function parseImages(): void
	{
		if ($this->firstImageRecord < 1 || $this->firstImageRecord >= count($this->records)) {
			return;
		}
		$count = 0;
		for ($i = $this->firstImageRecord; $i < count($this->records) && $count < self::MAX_IMAGES; $i++) {
			$record = $this->records[$i];
			if ($record === '' || strlen($record) > self::MAX_IMAGE_BYTES) {
				continue;
			}
			$mime = self::imageMime($record);
			if ($mime === null) {
				continue;
			}
			// recindex is 1-based from the first image record.
			$this->images[$i - $this->firstImageRecord + 1] = ['bytes' => $record, 'mime' => $mime];
			$count++;
		}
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
		if (str_starts_with($bytes, 'BM')) {
			return 'image/bmp';
		}
		return null;
	}

	/* ---------------- parts ---------------- */

	/** @return list<string> */
	private function parts(): array
	{
		if ($this->partsCache !== null) {
			return $this->partsCache;
		}
		$chunks = preg_split('/<mbp:pagebreak\b[^>]*>/i', $this->html) ?: [$this->html];
		$out = [];
		foreach ($chunks as $chunk) {
			if (trim($chunk) === '') {
				continue;
			}
			$out[] = $this->rewriteImages($chunk);
			if (count($out) >= self::MAX_PARTS) {
				break;
			}
		}
		$this->partsCache = $out === [] ? [$this->rewriteImages($this->html)] : $out;
		return $this->partsCache;
	}

	private function rewriteImages(string $html): string
	{
		$rewritten = preg_replace_callback('/<img\b[^>]*>/i', static function (array $match): string {
			if (preg_match('/recindex\s*=\s*["\']?\s*(\d+)/i', $match[0], $ref) === 1) {
				$index = (int)$ref[1];
				if ($index > 0) {
					return '<img src="mobi-image-' . $index . '" alt="">';
				}
			}
			return '<img alt="">';
		}, $html);
		return is_string($rewritten) ? $rewritten : $html;
	}

	private function labelFor(string $part, int $index): string
	{
		if (preg_match('/<h[1-3][^>]*>(.*?)<\/h[1-3]>/is', $part, $m) === 1) {
			$label = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($label !== '') {
				return mb_substr($label, 0, 200);
			}
		}
		// Kindle MOBI headings are often <p><font><b>Title</b></font></p>.
		if (preg_match('/<(?:b|strong)\b[^>]*>(.*?)<\/(?:b|strong)>/is', $part, $m) === 1) {
			$label = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($label !== '' && mb_strlen($label) <= 120) {
				return $label;
			}
		}
		if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $part, $m) === 1) {
			$label = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($label !== '') {
				return mb_substr($label, 0, 200);
			}
		}
		return 'Part ' . ($index + 1);
	}
}
