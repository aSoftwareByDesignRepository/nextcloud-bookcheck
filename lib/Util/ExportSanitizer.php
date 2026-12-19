<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * INV-5 / TM-31 / SEC-31: download, export and archive injection safety.
 *
 * - CSV cells starting with = + - @ TAB CR VT are prefixed so spreadsheet
 *   apps never evaluate them as formulas.
 * - Content-Disposition filenames are server-generated, RFC 5987 encoded,
 *   with CR/LF/quotes/control characters removed (no header injection).
 * - ZIP entry names are sanitized and traversal-free.
 */
final class ExportSanitizer
{
	public function csvCell(string $value): string
	{
		// Strip NUL and other control chars that break CSV parsers, keep tabs out.
		$value = str_replace(["\0", "\r\n"], ["", "\n"], $value);
		$first = $value !== '' ? $value[0] : '';
		if ($first !== '' && str_contains("=+-@\t\r\x0B", $first)) {
			$value = "'" . $value;
		}
		if (strpbrk($value, ",\"\n\r\t") !== false) {
			$value = '"' . str_replace('"', '""', $value) . '"';
		}
		return $value;
	}

	/** @param list<string|int|float|null> $cells */
	public function csvRow(array $cells): string
	{
		$out = [];
		foreach ($cells as $cell) {
			$out[] = $this->csvCell($cell === null ? '' : (string)$cell);
		}
		return implode(',', $out) . "\r\n";
	}

	/**
	 * Server-generated Content-Disposition value (RFC 5987 + ASCII fallback).
	 */
	public function contentDisposition(string $filename, string $disposition = 'attachment'): string
	{
		$clean = $this->safeFilename($filename, 'download');
		$ascii = preg_replace('/[^\x20-\x7E]/', '_', $clean) ?? 'download';
		$ascii = str_replace(['"', '\\'], '_', $ascii);
		return sprintf('%s; filename="%s"; filename*=UTF-8\'\'%s', $disposition, $ascii, rawurlencode($clean));
	}

	public function safeFilename(string $name, string $fallback = 'file'): string
	{
		$name = str_replace(["\r", "\n", "\0", "\x0B", '"', '\\', '/'], '', $name);
		$name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name;
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		$name = ltrim($name, '.');
		if ($name === '') {
			return $fallback;
		}
		return mb_substr($name, 0, 200);
	}

	public function zipEntryName(string $name): string
	{
		$name = str_replace('\\', '/', $name);
		$name = ltrim($name, '/');
		$parts = [];
		foreach (explode('/', $name) as $part) {
			$part = trim($part);
			if ($part === '' || $part === '.' || $part === '..') {
				continue;
			}
			$parts[] = preg_replace('/[\x00-\x1F<>:"|?*]/u', '_', $part) ?? '_';
		}
		return implode('/', $parts);
	}

	/** Plain-text Markdown body without control chars or front-matter break-out. */
	public function markdownText(string $value): string
	{
		$value = str_replace(["\r\n", "\r"], "\n", $value);
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
		// Neutralize a leading YAML front-matter fence.
		if (str_starts_with(ltrim($value), '---')) {
			$value = '\\' . $value;
		}
		return $value;
	}
}
