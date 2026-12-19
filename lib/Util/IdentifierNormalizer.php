<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-04 / AC-04-7 / NFR-36 / D-BKC-016 / NN-18: deterministic identifier
 * detection and normalization.
 *
 * Rules encoded here (and nowhere else):
 * - ISBN-13: strip spaces/hyphens; 13 digits starting 978/979 with a valid
 *   EAN-13 check digit → verified canonical isbn13.
 * - ISBN-10: strip spaces/hyphens; 9 digits + digit/X with a valid check
 *   digit → converted to the equivalent 978-prefixed ISBN-13. `979` has no
 *   ISBN-10 representation.
 * - Invalid checksum/length: retained with verified=false; shown with a
 *   warning but never used for matching, duplicate auto-join or anchors.
 * - ASIN is stored only when explicitly typed as ASIN/Amazon metadata. It is
 *   never inferred from a checksum-valid ISBN-10 and vice versa.
 * - Filename/free-text detection accepts a bare 13-digit 978/979 token with
 *   a valid check digit, or ISBN-10 only with explicit isbn/isbn10 context.
 *   Bare 10-digit tokens are never auto-detected (ASIN/numeric collisions).
 */
final class IdentifierNormalizer
{
	public const TYPE_ISBN10 = 'isbn10';
	public const TYPE_ISBN13 = 'isbn13';
	public const TYPE_ASIN = 'asin';
	public const TYPE_ISSN = 'issn';

	/** @var list<string> */
	public const PROVENANCES = [
		'embedded-opf',
		'pdf-xmp',
		'comicinfo-gtin',
		'fb2',
		'mobi',
		'calibre-db',
		'calibre-opf',
		'filename',
		'manual',
		'barcode',
	];

	/**
	 * Normalize one raw identifier with its provenance.
	 *
	 * @return array{
	 *   type:string,
	 *   rawValue:string,
	 *   normalizedValue:string,
	 *   provenance:string,
	 *   verified:bool,
	 *   canonicalIsbn13:?string
	 * }
	 */
	public function normalize(string $type, string $rawValue, string $provenance): array
	{
		$type = strtolower(trim($type));
		$rawValue = trim($rawValue);
		$provenance = in_array($provenance, self::PROVENANCES, true) ? $provenance : 'manual';

		if ($type === 'amazon') {
			$type = self::TYPE_ASIN;
		}
		if ($type === 'isbn') {
			$type = $this->looksLikeIsbn13($rawValue) ? self::TYPE_ISBN13 : self::TYPE_ISBN10;
		}

		$record = [
			'type' => $type,
			'rawValue' => $rawValue,
			'normalizedValue' => '',
			'provenance' => $provenance,
			'verified' => false,
			'canonicalIsbn13' => null,
		];

		return match ($type) {
			self::TYPE_ISBN13 => $this->normalizeIsbn13($record),
			self::TYPE_ISBN10 => $this->normalizeIsbn10($record),
			self::TYPE_ASIN => $this->normalizeAsin($record),
			self::TYPE_ISSN => $this->normalizeIssn($record),
			default => $this->normalizeOpaque($record),
		};
	}

	/**
	 * Detect identifiers in a filename or free-text token list.
	 *
	 * @return list<array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string}>
	 */
	public function detectFromText(string $text, string $provenance = 'filename'): array
	{
		$found = [];
		$seen = [];

		// Explicit isbn/isbn13/isbn10 context: e.g. "isbn 978-3-16-148410-0" or "isbn10: 0306406152".
		if (preg_match_all('/\b(?:isbn(?:-?1[03])?)\b[\s:._-]*(?:urn:isbn:)?([0-9Xx][0-9Xx\-\s]{8,20})/i', $text, $matches, PREG_SET_ORDER) === 1
			|| preg_match_all('/\b(?:isbn(?:-?1[03])?)\b[\s:._-]*(?:urn:isbn:)?([0-9Xx][0-9Xx\-\s]{8,20})/i', $text, $matches, PREG_SET_ORDER) > 1) {
			foreach ($matches as $match) {
				$candidate = trim($match[1]);
				$digits = preg_replace('/[^0-9Xx]/', '', $candidate) ?? '';
				if (strlen($digits) === 10 || strlen($digits) === 13) {
					$record = $this->normalize(strlen($digits) === 13 ? self::TYPE_ISBN13 : self::TYPE_ISBN10, $digits, $provenance);
					$key = $record['type'] . ':' . $record['normalizedValue'];
					if ($record['normalizedValue'] !== '' && !isset($seen[$key])) {
						$seen[$key] = true;
						$found[] = $record;
					}
				}
			}
		}

		// Standalone 13-digit 978/979 token with a valid check digit may be
		// auto-detected without context; invalid ones are not surfaced.
		if (preg_match_all('/(?<![0-9])(97[89][0-9\-\s]{9,17}[0-9])(?![0-9])/', $text, $matches)) {
			foreach ($matches[1] as $candidate) {
				$digits = preg_replace('/[^0-9]/', '', $candidate) ?? '';
				if (strlen($digits) !== 13) {
					continue;
				}
				$record = $this->normalize(self::TYPE_ISBN13, $digits, $provenance);
				if (!$record['verified']) {
					continue;
				}
				$key = $record['type'] . ':' . $record['normalizedValue'];
				if (!isset($seen[$key])) {
					$seen[$key] = true;
					$found[] = $record;
				}
			}
		}

		return $found;
	}

	/**
	 * Canonical ISBN-13 for matching: exactly one distinct verified value, else null.
	 *
	 * @param list<array{type:string,normalizedValue:string,verified:bool,canonicalIsbn13:?string}> $records
	 */
	public function canonicalIsbn13(array $records): ?string
	{
		$values = [];
		foreach ($records as $record) {
			if (($record['verified'] ?? false) && ($record['canonicalIsbn13'] ?? null) !== null) {
				$values[$record['canonicalIsbn13']] = true;
			}
		}
		return count($values) === 1 ? (string)array_key_first($values) : null;
	}

	/**
	 * True when records contain more than one distinct verified ISBN-13 and
	 * the UI must ask which edition is meant instead of silently choosing.
	 *
	 * @param list<array{verified:bool,canonicalIsbn13:?string}> $records
	 */
	public function hasConflictingIsbn(array $records): bool
	{
		$values = [];
		foreach ($records as $record) {
			if (($record['verified'] ?? false) && ($record['canonicalIsbn13'] ?? null) !== null) {
				$values[$record['canonicalIsbn13']] = true;
			}
		}
		return count($values) > 1;
	}

	public function isValidIsbn13(string $value): bool
	{
		$digits = preg_replace('/[^0-9]/', '', $value) ?? '';
		if (strlen($digits) !== 13 || !preg_match('/^97[89]/', $digits)) {
			return false;
		}
		return $this->ean13CheckDigit(substr($digits, 0, 12)) === (int)$digits[12];
	}

	public function isValidIsbn10(string $value): bool
	{
		$clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $value) ?? '');
		if (strlen($clean) !== 10 || !preg_match('/^[0-9]{9}[0-9X]$/', $clean)) {
			return false;
		}
		$sum = 0;
		for ($i = 0; $i < 10; $i++) {
			$digit = $clean[$i] === 'X' ? 10 : (int)$clean[$i];
			$sum += $digit * (10 - $i);
		}
		return $sum % 11 === 0;
	}

	public function isbn10ToIsbn13(string $value): ?string
	{
		$clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $value) ?? '');
		if (!$this->isValidIsbn10($clean)) {
			return null;
		}
		$base = '978' . substr($clean, 0, 9);
		return $base . $this->ean13CheckDigit($base);
	}

	/** @param array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string} $record */
	private function normalizeIsbn13(array $record): array
	{
		$digits = preg_replace('/[^0-9]/', '', $record['rawValue']) ?? '';
		$record['normalizedValue'] = $digits;
		if ($this->isValidIsbn13($digits)) {
			$record['verified'] = true;
			$record['canonicalIsbn13'] = $digits;
		}
		return $record;
	}

	/** @param array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string} $record */
	private function normalizeIsbn10(array $record): array
	{
		$clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $record['rawValue']) ?? '');
		$record['normalizedValue'] = $clean;
		if ($this->isValidIsbn10($clean)) {
			$record['verified'] = true;
			$record['canonicalIsbn13'] = $this->isbn10ToIsbn13($clean);
		}
		return $record;
	}

	/** @param array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string} $record */
	private function normalizeAsin(array $record): array
	{
		$asin = strtoupper(trim($record['rawValue']));
		$record['normalizedValue'] = $asin;
		$record['verified'] = (bool)preg_match('/^[A-Z0-9]{10}$/', $asin);
		return $record;
	}

	/** @param array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string} $record */
	private function normalizeIssn(array $record): array
	{
		$clean = strtoupper(preg_replace('/[^0-9Xx]/', '', $record['rawValue']) ?? '');
		$record['normalizedValue'] = $clean;
		if (strlen($clean) === 8 && preg_match('/^[0-9]{7}[0-9X]$/', $clean)) {
			$sum = 0;
			for ($i = 0; $i < 7; $i++) {
				$sum += (int)$clean[$i] * (8 - $i);
			}
			$check = (11 - ($sum % 11)) % 11;
			$expected = $check === 10 ? 'X' : (string)$check;
			$record['verified'] = $clean[7] === $expected;
		}
		return $record;
	}

	/** @param array{type:string,rawValue:string,normalizedValue:string,provenance:string,verified:bool,canonicalIsbn13:?string} $record */
	private function normalizeOpaque(array $record): array
	{
		$record['normalizedValue'] = trim($record['rawValue']);
		$record['verified'] = $record['normalizedValue'] !== '';
		return $record;
	}

	private function looksLikeIsbn13(string $value): bool
	{
		return strlen(preg_replace('/[^0-9]/', '', $value) ?? '') === 13;
	}

	private function ean13CheckDigit(string $twelveDigits): int
	{
		$sum = 0;
		for ($i = 0; $i < 12; $i++) {
			$sum += (int)$twelveDigits[$i] * ($i % 2 === 0 ? 1 : 3);
		}
		return (10 - ($sum % 10)) % 10;
	}
}
