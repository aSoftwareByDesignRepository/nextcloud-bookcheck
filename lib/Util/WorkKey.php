<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-04/FM-09: deterministic work/edition keys.
 *
 * A verified canonical ISBN-13 identifies a work across editions; without one
 * the fallback is normalized title + first author (never a bare title). Unverified
 * identifiers never participate (NN-18).
 */
final class WorkKey
{
	/** Higher wins when choosing the primary edition. */
	public const FORMAT_PRIORITY = [
		'epub' => 100,
		'kepub' => 95,
		'pdf' => 80,
		'azw3' => 70,
		'mobi' => 65,
		'azw' => 60,
		'fb2' => 55,
		'djvu' => 40,
		'cbz' => 30,
		'cbr' => 25,
		'cb7' => 20,
	];

	public function key(?string $canonicalIsbn13, string $title, string $author): string
	{
		$isbn = $canonicalIsbn13 !== null ? preg_replace('/[^0-9Xx]/', '', $canonicalIsbn13) ?? '' : '';
		if (strlen($isbn) === 13 && $this->isValidIsbn13($isbn)) {
			return 'isbn:' . $isbn;
		}
		return 'ta:' . $this->normalize($title) . '|' . $this->normalize($author);
	}

	/** Check-digit validation so an unverified value can never anchor a work. */
	private function isValidIsbn13(string $digits): bool
	{
		if (!preg_match('/^97[89][0-9]{10}$/', $digits)) {
			return false;
		}
		$sum = 0;
		for ($i = 0; $i < 12; $i++) {
			$sum += (int)$digits[$i] * ($i % 2 === 0 ? 1 : 3);
		}
		return (10 - ($sum % 10)) % 10 === (int)$digits[12];
	}

	/** @param list<array{bookId:int,format:string}> $editions */
	public function primaryEditionId(array $editions): ?int
	{
		$best = null;
		$bestScore = -1;
		foreach ($editions as $edition) {
			$score = self::FORMAT_PRIORITY[strtolower($edition['format'])] ?? 0;
			if ($score > $bestScore) {
				$bestScore = $score;
				$best = $edition['bookId'];
			}
		}
		return $best;
	}

	public function normalize(string $value): string
	{
		$value = mb_strtolower(trim($value), 'UTF-8');
		$value = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $value);
		$value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
		return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
	}
}
