<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-03 / AC-03-3: documented match score for dock/request duplicates.
 *
 * - same verified canonical ISBN-13 (valid ISBN-10 already converted): 95
 * - exact saved provider id: 95
 * - different valid ISBNs: 10
 * - otherwise title (≤55) + authors (≤30) + year (10) + series (5)
 *
 * Unverified identifiers never contribute an ISBN score (NN-18). The score
 * is a hint, not proof: title+author alone never auto-joins.
 */
final class MatchScore
{
	/** @var list<string> */
	private const STOP_WORDS = ['a', 'an', 'and', 'der', 'die', 'das', 'the', 'of', 'to', 'in', 'on', 'for', 'with', 'und', 'et', 'le', 'la', 'les'];

	/**
	 * @param array{
	 *   title?:string, authors?:list<string>, year?:int|null, series?:string|null,
	 *   isbn13?:string|null, providerId?:string|null, unverifiedIdentifiers?:list<string>
	 * } $book
	 * @param array{
	 *   title?:string, authors?:list<string>, year?:int|null, series?:string|null,
	 *   isbn13?:string|null, providerId?:string|null, unverifiedIdentifiers?:list<string>
	 * } $candidate
	 * @return array{score:int,reasons:list<string>}
	 */
	public function score(array $book, array $candidate): array
	{
		$reasons = [];

		$bookIsbn = $this->verifiedIsbn($book);
		$candidateIsbn = $this->verifiedIsbn($candidate);
		if ($bookIsbn !== null && $candidateIsbn !== null) {
			if ($bookIsbn === $candidateIsbn) {
				return ['score' => 95, 'reasons' => ['isbn_same']];
			}
			// A valid but different ISBN is strong negative evidence.
			return ['score' => 10, 'reasons' => ['isbn_different']];
		}

		$bookProvider = trim((string)($book['providerId'] ?? ''));
		$candidateProvider = trim((string)($candidate['providerId'] ?? ''));
		if ($bookProvider !== '' && $candidateProvider !== '' && $bookProvider === $candidateProvider) {
			return ['score' => 95, 'reasons' => ['provider_id_same']];
		}

		$score = 0.0;
		$titleScore = $this->titleScore((string)($book['title'] ?? ''), (string)($candidate['title'] ?? ''));
		$score += $titleScore;
		$reasons[] = 'title_' . (int)$titleScore;

		$authorScore = $this->authorScore($book['authors'] ?? [], $candidate['authors'] ?? []);
		$score += $authorScore;
		$reasons[] = 'authors_' . (int)$authorScore;

		$bookYear = $book['year'] ?? null;
		$candidateYear = $candidate['year'] ?? null;
		if (is_int($bookYear) && is_int($candidateYear) && $bookYear > 0 && $candidateYear > 0) {
			if ($bookYear === $candidateYear) {
				$score += 10;
				$reasons[] = 'year_exact';
			} elseif (abs($bookYear - $candidateYear) === 1) {
				$score += 5;
				$reasons[] = 'year_near';
			}
		}

		$bookSeries = $this->normalize((string)($book['series'] ?? ''));
		$candidateSeries = $this->normalize((string)($candidate['series'] ?? ''));
		if ($bookSeries !== '' && $bookSeries === $candidateSeries) {
			$score += 5;
			$reasons[] = 'series_exact';
		}

		return ['score' => max(0, min(100, (int)round($score))), 'reasons' => $reasons];
	}

	private function verifiedIsbn(array $entity): ?string
	{
		$isbn = trim((string)($entity['isbn13'] ?? ''));
		if ($isbn === '') {
			return null;
		}
		// Only a checksum-valid canonical value may anchor ISBN matching.
		$normalizer = new IdentifierNormalizer();
		if (!$normalizer->isValidIsbn13($isbn)) {
			return null;
		}
		return $isbn;
	}

	private function titleScore(string $a, string $b): float
	{
		$na = $this->normalize($a);
		$nb = $this->normalize($b);
		if ($na === '' || $nb === '') {
			return 0.0;
		}
		$tokensA = array_values(array_diff(explode(' ', $na), self::STOP_WORDS));
		$tokensB = array_values(array_diff(explode(' ', $nb), self::STOP_WORDS));
		sort($tokensA);
		sort($tokensB);
		if ($tokensA !== [] && $tokensA === $tokensB) {
			return 55.0; // exact after case/stop-word/subtitle normalization
		}
		if ($na === $nb) {
			return 55.0;
		}
		if (str_contains($na, $nb) || str_contains($nb, $na)) {
			return 40.0;
		}
		if ($tokensA === [] || $tokensB === []) {
			return 0.0;
		}
		$overlap = count(array_intersect($tokensA, $tokensB));
		$ratio = $overlap / max(count($tokensA), count($tokensB));
		return 55.0 * $ratio;
	}

	/** @param list<string> $a @param list<string> $b */
	private function authorScore(array $a, array $b): float
	{
		$na = array_values(array_filter(array_map(fn($x) => $this->normalize((string)$x), $a)));
		$nb = array_values(array_filter(array_map(fn($x) => $this->normalize((string)$x), $b)));
		if ($na === [] || $nb === []) {
			return 0.0;
		}
		if ($na[0] === $nb[0]) {
			return 30.0;
		}
		$overlap = count(array_intersect($na, $nb));
		return 30.0 * ($overlap / max(count($na), count($nb)));
	}

	private function normalize(string $value): string
	{
		$value = mb_strtolower(trim($value), 'UTF-8');
		$value = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $value);
		$value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
		return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
	}
}
