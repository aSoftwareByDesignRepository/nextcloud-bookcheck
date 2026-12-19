<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-04/FM-09: deterministic duplicate/edition clustering for one user's own
 * library. Pure logic, no I/O.
 *
 * Signals, strongest first:
 *  1. content fingerprint (the same file bytes indexed twice),
 *  2. verified identifier (ISBN/ASIN/UUID/provider id) shared by two books,
 *  3. exact normalized title + first author,
 *  4. fuzzy title similarity with a compatible author.
 *
 * Unverified identifiers never participate (NN-18). Fuzzy matching is blocked
 * by title token so it stays near-linear on a real library, and generic title
 * words are ignored so "Hope Rises" and "Hope Rises: A Novel" collapse while
 * "Dune" and "Dune Messiah" do not.
 */
final class DuplicateMatcher
{
	public const FUZZY_THRESHOLD = 0.82;
	public const MIN_FUZZY_TITLE_LENGTH = 4;
	public const MAX_BLOCK_SIZE = 500;

	public const REASON_FINGERPRINT = 'fingerprint';
	public const REASON_IDENTIFIER = 'identifier';
	public const REASON_TITLE_AUTHOR = 'title_author';
	public const REASON_FUZZY_TITLE = 'fuzzy_title';

	private const TITLE_STOPWORDS = [
		'a', 'an', 'the', 'novel', 'roman', 'edition', 'illustrated', 'uncensored',
		'vol', 'volume', 'book', 'band', 'der', 'die', 'das', 'ein', 'eine', 'le', 'la', 'les',
	];

	/** @var array<string,int> */
	private array $parent = [];

	public function __construct(private WorkKey $workKey)
	{
	}

	/**
	 * @param list<array{
	 *   id:int, title:string, authors:list<string>,
	 *   identifiers?:list<array{type:string,value:string,verified:bool}>,
	 *   fingerprints?:list<string>
	 * }> $books
	 * @return list<array{
	 *   key:string, title:string, reason:string, signals:list<string>,
	 *   score:float, evidence:string, books:list<int>
	 * }>
	 */
	public function group(array $books): array
	{
		$this->parent = [];
		$prepared = [];
		foreach ($books as $book) {
			$id = (int)$book['id'];
			if ($id < 1 || isset($prepared[$id])) {
				continue;
			}
			$titleKey = $this->titleKey((string)$book['title']);
			$authors = [];
			foreach (($book['authors'] ?? []) as $author) {
				if (is_string($author) && trim($author) !== '') {
					$normalized = $this->workKey->normalize($author);
					if ($normalized !== '') {
						$authors[$normalized] = true;
					}
				}
			}
			$identifiers = [];
			foreach (($book['identifiers'] ?? []) as $identifier) {
				if (!is_array($identifier) || !($identifier['verified'] ?? false)) {
					continue;
				}
				$type = strtolower(trim((string)($identifier['type'] ?? '')));
				$value = strtoupper(preg_replace('/[^0-9A-Za-z-]/', '', (string)($identifier['value'] ?? '')) ?? '');
				if ($type !== '' && strlen($value) >= 4) {
					$identifiers[$this->identifierType($type) . ':' . $value] = true;
				}
			}
			$fingerprints = [];
			foreach (($book['fingerprints'] ?? []) as $fingerprint) {
				if (is_string($fingerprint) && strlen($fingerprint) >= 16) {
					$fingerprints[$fingerprint] = true;
				}
			}
			$prepared[$id] = [
				'id' => $id,
				'title' => (string)$book['title'],
				'titleKey' => $titleKey,
				'authors' => array_keys($authors),
				'identifiers' => array_keys($identifiers),
				'fingerprints' => array_keys($fingerprints),
			];
			$this->parent[(string)$id] = (string)$id;
		}

		$edges = [];
		$this->linkBy($prepared, 'fingerprints', self::REASON_FINGERPRINT, 1.0, $edges);
		$this->linkBy($prepared, 'identifiers', self::REASON_IDENTIFIER, 0.95, $edges);
		$this->linkBy($prepared, 'titleAuthor', self::REASON_TITLE_AUTHOR, 0.9, $edges);
		$this->linkFuzzy($prepared, $edges);

		$groups = [];
		foreach (array_keys($prepared) as $id) {
			$root = $this->find((string)$id);
			$groups[$root][] = $id;
		}

		$out = [];
		foreach ($groups as $root => $ids) {
			if (count($ids) < 2) {
				continue;
			}
			$best = null;
			$signals = [];
			foreach ($edges as [$a, $b, $reason, $score, $evidence]) {
				if ($this->find((string)$a) !== (string)$root) {
					continue;
				}
				$signals[$reason] = true;
				if ($best === null || $score > $best[3]) {
					$best = [$a, $b, $reason, $score, $evidence];
				}
			}
			$reason = $best[2] ?? self::REASON_TITLE_AUTHOR;
			$score = $best[3] ?? 0.9;
			sort($ids);
			$firstTitle = $prepared[$ids[0]]['title'];
			$signalList = array_keys($signals);
			usort($signalList, fn(string $x, string $y): int => $this->rank($x) <=> $this->rank($y));
			$out[] = [
				'key' => $reason . ':' . implode('-', $ids),
				'title' => $firstTitle !== '' ? $firstTitle : 'Untitled',
				'reason' => $reason,
				'signals' => $signalList,
				'score' => round($score, 3),
				'evidence' => $best[4] ?? '',
				'books' => $ids,
			];
		}
		usort($out, static function (array $a, array $b): int {
			return $b['score'] <=> $a['score'] ?: strnatcasecmp($a['title'], $b['title']);
		});
		return $out;
	}

	/**
	 * Group by an exact signal and union every member.
	 *
	 * @param array<int,array<string,mixed>> $prepared
	 * @param list<array{0:int,1:int,2:string,3:float,4:string}> $edges
	 */
	private function linkBy(array $prepared, string $field, string $reason, float $score, array &$edges): void
	{
		$buckets = [];
		foreach ($prepared as $book) {
			if ($field === 'titleAuthor') {
				$author = $book['authors'][0] ?? '';
				if ($book['titleKey'] === '') {
					continue;
				}
				$keys = ['ta:' . $book['titleKey'] . '|' . $author];
			} else {
				$keys = $book[$field];
			}
			foreach ($keys as $key) {
				$buckets[$field . ':' . $key][] = $book['id'];
			}
		}
		foreach ($buckets as $key => $ids) {
			$first = $ids[0];
			foreach (array_slice($ids, 1) as $id) {
				$this->union((string)$first, (string)$id);
				$edges[] = [$first, $id, $reason, $score, $this->evidence($reason, substr($key, strlen($field) + 1))];
			}
		}
	}

	/**
	 * Fuzzy pass: block by the first meaningful title token, compare only
	 * within a block, require author compatibility.
	 *
	 * @param array<int,array<string,mixed>> $prepared
	 * @param list<array{0:int,1:int,2:string,3:float,4:string}> $edges
	 */
	private function linkFuzzy(array $prepared, array &$edges): void
	{
		$blocks = [];
		foreach ($prepared as $book) {
			$tokens = $this->tokens($book['titleKey']);
			if ($tokens === [] || mb_strlen($book['titleKey']) < self::MIN_FUZZY_TITLE_LENGTH) {
				continue;
			}
			$blocks[$tokens[0]][] = $book['id'];
		}
		foreach ($blocks as $ids) {
			if (count($ids) < 2 || count($ids) > self::MAX_BLOCK_SIZE) {
				continue;
			}
			$count = count($ids);
			for ($i = 0; $i < $count; $i++) {
				for ($j = $i + 1; $j < $count; $j++) {
					$a = $prepared[$ids[$i]];
					$b = $prepared[$ids[$j]];
					if ($this->find((string)$a['id']) === $this->find((string)$b['id'])) {
						continue;
					}
					if (!$this->authorCompatible($a['authors'], $b['authors'])) {
						continue;
					}
					$similarity = $this->titleSimilarity($a['titleKey'], $b['titleKey']);
					if ($similarity < self::FUZZY_THRESHOLD) {
						continue;
					}
					$this->union((string)$a['id'], (string)$b['id']);
					$edges[] = [$a['id'], $b['id'], self::REASON_FUZZY_TITLE, 0.5 + 0.4 * $similarity, $this->evidence(self::REASON_FUZZY_TITLE, (string)round($similarity * 100) . '%')];
				}
			}
		}
	}

	public function titleSimilarity(string $a, string $b): float
	{
		if ($a === '' || $b === '') {
			return 0.0;
		}
		if ($a === $b) {
			return 1.0;
		}
		$a = mb_substr($a, 0, 200);
		$b = mb_substr($b, 0, 200);
		$max = max(strlen($a), strlen($b));
		$ratio = $max > 0 ? 1 - (levenshtein($a, $b) / $max) : 0.0;
		$ta = $this->tokens($a);
		$tb = $this->tokens($b);
		$union = count(array_unique(array_merge($ta, $tb)));
		$inter = count(array_intersect($ta, $tb));
		$jaccard = $union > 0 ? $inter / $union : 0.0;
		return max($ratio, $jaccard * 0.95);
	}

	/** @param list<string> $a @param list<string> $b */
	private function authorCompatible(array $a, array $b): bool
	{
		if ($a === [] || $b === []) {
			return true; // unknown author: title evidence decides
		}
		foreach ($a as $x) {
			foreach ($b as $y) {
				if ($x === $y || str_contains($x, $y) || str_contains($y, $x)) {
					return true;
				}
				$lastX = substr($x, (int)strrpos($x, ' ') + 1);
				$lastY = substr($y, (int)strrpos($y, ' ') + 1);
				if (strlen($lastX) >= 3 && $lastX === $lastY) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return list<string> */
	private function tokens(string $titleKey): array
	{
		$out = [];
		foreach (explode(' ', $titleKey) as $token) {
			if ($token !== '' && !in_array($token, self::TITLE_STOPWORDS, true)) {
				$out[] = $token;
			}
		}
		return $out;
	}

	private function titleKey(string $title): string
	{
		$normalized = $this->workKey->normalize($title);
		// "Title: Subtitle" editions: keep both forms comparable.
		return $normalized;
	}

	private function identifierType(string $type): string
	{
		return match ($type) {
			'isbn', 'isbn10', 'isbn13' => 'isbn',
			'google', 'googlebooks' => 'google',
			default => $type,
		};
	}

	private function evidence(string $reason, string $value): string
	{
		// Machine-neutral: the client localizes the sentence and prints the
		// identifier or percentage verbatim.
		return match ($reason) {
			self::REASON_IDENTIFIER => $value,
			self::REASON_FUZZY_TITLE => $value,
			default => '',
		};
	}

	private function rank(string $reason): int
	{
		return match ($reason) {
			self::REASON_FINGERPRINT => 0,
			self::REASON_IDENTIFIER => 1,
			self::REASON_TITLE_AUTHOR => 2,
			self::REASON_FUZZY_TITLE => 3,
			default => 4,
		};
	}

	/* ---------------- union-find ---------------- */

	private function find(string $id): string
	{
		$root = $id;
		while (($this->parent[$root] ?? $root) !== $root) {
			$root = $this->parent[$root];
		}
		while (($this->parent[$id] ?? $id) !== $root) {
			$next = $this->parent[$id];
			$this->parent[$id] = $root;
			$id = $next;
		}
		return $root;
	}

	private function union(string $a, string $b): void
	{
		$ra = $this->find($a);
		$rb = $this->find($b);
		if ($ra !== $rb) {
			$this->parent[$rb] = $ra;
		}
	}
}
