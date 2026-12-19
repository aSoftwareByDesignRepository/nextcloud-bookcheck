<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-08 / AC-08-7…9 / NFR-37 / D-BKC-018: tolerant Kindle `My Clippings.txt`
 * parser.
 *
 * Handles UTF-8 BOM, CRLF/LF, ten-`=` block separators, `Title (Author)`
 * header variants, localized clipping-type/date headers (EN/DE/FR/ES/PT/IT/
 * NL) plus older `Loc.` notation, roman/arabic pages, abbreviated location
 * ranges, note/bookmark/highlight entries, clipping-limit placeholders and
 * malformed blocks. Never throws on malformed input and never stores
 * clipping-limit notices as quotes.
 *
 * The raw date string is always retained. Parsed dates are flagged
 * `timezone-unknown` because Kindle writes local device time without a zone,
 * so they are never authoritative for conflict resolution.
 *
 * Clipping text is user data: this class performs no I/O, logging or
 * provider calls, so text cannot leak from parsing.
 */
final class KindleClippingsParser
{
	public const DEFAULT_MAX_BYTES = 10 * 1024 * 1024;
	public const DEFAULT_MAX_ENTRIES = 50000;

	public const KIND_HIGHLIGHT = 'highlight';
	public const KIND_NOTE = 'note';
	public const KIND_BOOKMARK = 'bookmark';
	public const KIND_UNKNOWN = 'unknown';

	/** @var list<string> */
	private const HIGHLIGHT_WORDS = ['highlight', 'markierung', 'surlign', 'subray', 'destaque', 'evidenzia', 'markering', 'unterstreichung'];

	/** @var list<string> */
	private const NOTE_WORDS = ['note', 'notiz', 'nota', 'annotazione', 'notitie', 'anotação', 'anotacion'];

	/** @var list<string> */
	private const BOOKMARK_WORDS = ['bookmark', 'lesezeichen', 'signet', 'marcador', 'segnalibro', 'bladwijzer'];

	/** @var list<string> */
	private const LIMIT_MARKERS = [
		'clipping limit',
		'clip limit',
		'grenze für ausschnitte',
		'limite de découpage',
		'límite de recorte',
		'limite de recorte',
		'limite di ritaglio',
		'knipsel limiet',
	];

	/**
	 * Parse a clippings file.
	 *
	 * @return array{
	 *   entries:list<array{kind:string,title:string,author:string,pageRaw:string,page:int|null,locationRaw:string,locationStart:int|null,locationEnd:int|null,dateRaw:string,dateParsed:string|null,dateCertainty:string|null,content:string,block:int,warnings:list<string>}>,
	 *   stats:array{blocks:int,entries:int,malformed:int,limitNotices:int,truncated:bool},
	 *   books:array<string,array{title:string,author:string,entries:int}>
	 * }
	 */
	public function parse(string $content, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxEntries = self::DEFAULT_MAX_ENTRIES): array
	{
		$truncated = false;
		if (strlen($content) > $maxBytes) {
			$content = substr($content, 0, $maxBytes);
			$truncated = true;
		}

		// Strip UTF-8 BOM; normalize line endings.
		if (str_starts_with($content, "\xEF\xBB\xBF")) {
			$content = substr($content, 3);
		}
		$content = str_replace(["\r\n", "\r"], "\n", $content);

		$lines = explode("\n", $content);
		$blocks = [];
		$current = [];
		foreach ($lines as $line) {
			if (preg_match('/^={10,}\s*$/', $line) === 1) {
				if ($current !== []) {
					$blocks[] = $current;
					$current = [];
				}
				continue;
			}
			$current[] = $line;
		}
		if ($current !== []) {
			$blocks[] = $current;
		}

		$entries = [];
		$malformed = 0;
		$limitNotices = 0;
		$books = [];

		foreach ($blocks as $blockIndex => $blockLines) {
			if (trim(implode('', $blockLines)) === '') {
				continue;
			}
			if (count($entries) >= $maxEntries) {
				$truncated = true;
				break;
			}

			$parsed = $this->parseBlock($blockLines, $blockIndex);
			if ($parsed === null) {
				$malformed++;
				continue;
			}
			if ($parsed['kind'] === 'limit-notice') {
				$limitNotices++;
				continue;
			}
			if ($parsed['kind'] === self::KIND_UNKNOWN) {
				$malformed++;
				continue;
			}

			$entries[] = $parsed;
			$groupKey = $this->bookKey($parsed['title'], $parsed['author']);
			if (!isset($books[$groupKey])) {
				$books[$groupKey] = ['title' => $parsed['title'], 'author' => $parsed['author'], 'entries' => 0];
			}
			$books[$groupKey]['entries']++;
		}

		return [
			'entries' => $entries,
			'stats' => [
				'blocks' => count($blocks),
				'entries' => count($entries),
				'malformed' => $malformed,
				'limitNotices' => $limitNotices,
				'truncated' => $truncated,
			],
			'books' => $books,
		];
	}

	/**
	 * Stable book grouping key: normalized title + author.
	 */
	public function bookKey(string $title, string $author): string
	{
		$normalize = static function (string $value): string {
			$value = mb_strtolower(trim($value), 'UTF-8');
			$value = preg_replace('/\s+/u', ' ', $value) ?? $value;
			return preg_replace('/[^\p{L}\p{N} ]+/u', '', $value) ?? $value;
		};
		return $normalize($title) . "\0" . $normalize($author);
	}

	/**
	 * Deterministic fingerprint for idempotent re-import and tombstone
	 * suppression. Does not include the raw date (it is unreliable).
	 */
	public function fingerprint(array $entry): string
	{
		$content = preg_replace('/\s+/u', ' ', trim((string)$entry['content'])) ?? '';
		return hash('sha256', implode("\0", [
			(string)$entry['kind'],
			mb_strtolower(trim((string)$entry['title'])),
			mb_strtolower(trim((string)$entry['author'])),
			(string)($entry['locationStart'] ?? ''),
			(string)($entry['locationEnd'] ?? ''),
			mb_strtolower($content),
		]));
	}

	/**
	 * Group one book's entries for the import preview:
	 * - exact fingerprints are duplicates (skipped),
	 * - a highlight fully contained in a longer highlight of the same book
	 *   merges into it (longer wins; equal length keeps the newer raw date),
	 * - a note attaches to the highlight whose range contains/ends at the
	 *   note location, else stays standalone.
	 *
	 * @param list<array<string,mixed>> $entries
	 * @return array{
	 *   keep:list<array<string,mixed>>,
	 *   duplicates:int,
	 *   merged:int,
	 *   notesAttached:int,
	 *   standaloneNotes:int
	 * }
	 */
	public function groupBookEntries(array $entries): array
	{
		$seen = [];
		$duplicates = 0;
		$unique = [];
		foreach ($entries as $entry) {
			$fp = $this->fingerprint($entry);
			if (isset($seen[$fp])) {
				$duplicates++;
				continue;
			}
			$seen[$fp] = true;
			$entry['fingerprint'] = $fp;
			$unique[] = $entry;
		}

		$highlights = [];
		$notes = [];
		$others = [];
		foreach ($unique as $entry) {
			if ($entry['kind'] === self::KIND_HIGHLIGHT) {
				$highlights[] = $entry;
			} elseif ($entry['kind'] === self::KIND_NOTE) {
				$notes[] = $entry;
			} else {
				$others[] = $entry;
			}
		}

		$merged = 0;
		$kept = [];
		usort($highlights, static fn (array $a, array $b): int => ($b['locationStart'] ?? 0) <=> ($a['locationStart'] ?? 0));
		foreach ($highlights as $candidate) {
			$absorbed = false;
			foreach ($kept as $index => $existing) {
				if ($this->highlightsOverlapOrContain($existing, $candidate)) {
					$absorbed = true;
					$merged++;
					// Longer text wins; equal length keeps the newer raw date.
					$existingLen = mb_strlen((string)$existing['content']);
					$candidateLen = mb_strlen((string)$candidate['content']);
					if ($candidateLen > $existingLen
						|| ($candidateLen === $existingLen && strcmp((string)$candidate['dateRaw'], (string)$existing['dateRaw']) > 0)) {
						$kept[$index] = $candidate + ['mergedInto' => null];
					}
					break;
				}
			}
			if (!$absorbed) {
				$kept[] = $candidate;
			}
		}

		$notesAttached = 0;
		$standaloneNotes = 0;
		foreach ($notes as $note) {
			$attached = false;
			foreach ($kept as $index => $highlight) {
				if ($this->noteBelongsToHighlight($note, $highlight)) {
					$kept[$index]['attachedNotes'][] = $note;
					$notesAttached++;
					$attached = true;
					break;
				}
			}
			if (!$attached) {
				$standaloneNotes++;
				$kept[] = $note;
			}
		}

		return [
			'keep' => array_merge(array_values($kept), $others),
			'duplicates' => $duplicates,
			'merged' => $merged,
			'notesAttached' => $notesAttached,
			'standaloneNotes' => $standaloneNotes,
		];
	}

	/**
	 * @param list<string> $lines
	 * @return array<string,mixed>|null null = malformed
	 */
	private function parseBlock(array $lines, int $blockIndex): ?array
	{
		while ($lines !== [] && trim(end($lines)) === '') {
			array_pop($lines);
		}
		while ($lines !== [] && trim($lines[0]) === '') {
			array_shift($lines);
		}
		if ($lines === []) {
			return null;
		}

		$header = trim($lines[0]);
		[$title, $author] = $this->parseHeader($header);
		if ($title === '') {
			return null;
		}

		$typeLine = count($lines) > 1 ? trim($lines[1]) : '';
		if ($typeLine === '') {
			return null;
		}

		$kind = $this->classifyKind($typeLine);
		$content = trim(implode("\n", array_slice($lines, 2)));
		if ($this->isLimitNotice($content)) {
			return ['kind' => 'limit-notice'];
		}
		if ($kind === self::KIND_UNKNOWN) {
			// Older format without a type word but with Loc./page data is a highlight.
			if (preg_match('/\b(?:loc\.?|location|position|seite|page)\b/i', $typeLine) === 1) {
				$kind = self::KIND_HIGHLIGHT;
			} else {
				return ['kind' => self::KIND_UNKNOWN, 'block' => $blockIndex];
			}
		}

		$pageRaw = $this->extractPage($typeLine);
		$page = $pageRaw !== '' && ctype_digit($pageRaw) ? (int)$pageRaw : null;
		[$locationStart, $locationEnd, $locationRaw] = $this->extractLocation($typeLine);
		$dateRaw = $this->extractDate($typeLine);
		$dateParsed = $this->parseDateBestEffort($dateRaw);

		$warnings = [];
		if ($locationRaw === '' && $pageRaw === '') {
			$warnings[] = 'no_position';
		}
		if ($dateParsed === null && $dateRaw !== '') {
			$warnings[] = 'date_unparsed';
		}

		return [
			'kind' => $kind,
			'title' => $title,
			'author' => $author,
			'pageRaw' => $pageRaw,
			'page' => $page,
			'locationRaw' => $locationRaw,
			'locationStart' => $locationStart,
			'locationEnd' => $locationEnd,
			'dateRaw' => $dateRaw,
			'dateParsed' => $dateParsed,
			'dateCertainty' => $dateParsed !== null ? 'timezone-unknown' : null,
			'content' => $content,
			'block' => $blockIndex,
			'warnings' => $warnings,
		];
	}

	/** @return array{0:string,1:string} */
	private function parseHeader(string $header): array
	{
		$header = trim($header);
		if ($header === '') {
			return ['', ''];
		}
		// Author is the last parenthesized group; titles may contain parentheses.
		if (preg_match('/^(.*)\(([^()]*)\)\s*$/u', $header, $m) === 1) {
			$title = trim($m[1]);
			$author = trim($m[2]);
			if ($title !== '') {
				return [$title, $author];
			}
		}
		return [$header, ''];
	}

	private function classifyKind(string $typeLine): string
	{
		$lower = mb_strtolower($typeLine, 'UTF-8');
		foreach (self::BOOKMARK_WORDS as $word) {
			if (str_contains($lower, $word)) {
				return self::KIND_BOOKMARK;
			}
		}
		foreach (self::NOTE_WORDS as $word) {
			if (preg_match('/\b' . preg_quote($word, '/') . '\b/u', $lower) === 1) {
				return self::KIND_NOTE;
			}
		}
		foreach (self::HIGHLIGHT_WORDS as $word) {
			if (str_contains($lower, $word)) {
				return self::KIND_HIGHLIGHT;
			}
		}
		return self::KIND_UNKNOWN;
	}

	private function isLimitNotice(string $content): bool
	{
		$lower = mb_strtolower($content, 'UTF-8');
		foreach (self::LIMIT_MARKERS as $marker) {
			if (str_contains($lower, $marker)) {
				return true;
			}
		}
		return false;
	}

	private function extractPage(string $typeLine): string
	{
		if (preg_match('/\b(?:page|seite|página|pagina|pág\.|pag\.|p\.)\s*([ivxlcdm]+|\d+)/iu', $typeLine, $m) === 1) {
			return mb_strtolower($m[1], 'UTF-8');
		}
		return '';
	}

	/** @return array{0:int|null,1:int|null,2:string} */
	private function extractLocation(string $typeLine): array
	{
		if (preg_match('/\b(?:loc\.?|location|position|pos\.?|emplacement|posizione|locatie|posição|posición)\s*([0-9]+)(?:\s*[-\x{2013}]\s*([0-9]+))?/iu', $typeLine, $m) !== 1) {
			return [null, null, ''];
		}
		$start = (int)$m[1];
		$end = isset($m[2]) && $m[2] !== '' ? $this->expandAbbreviatedEnd($start, $m[2]) : $start;
		$raw = isset($m[2]) && $m[2] !== '' ? $m[1] . '-' . $m[2] : $m[1];
		return [$start, $end, $raw];
	}

	/**
	 * Kindle abbreviates range ends: 123-25 means 123-125. If the end is
	 * shorter than the start, prepend the missing leading digits of start.
	 */
	private function expandAbbreviatedEnd(int $start, string $endDigits): int
	{
		if (strlen($endDigits) >= strlen((string)$start)) {
			return (int)$endDigits;
		}
		$startStr = (string)$start;
		$prefix = substr($startStr, 0, strlen($startStr) - strlen($endDigits));
		$expanded = (int)($prefix . $endDigits);
		return $expanded >= $start ? $expanded : (int)$endDigits;
	}

	private function extractDate(string $typeLine): string
	{
		$markers = ['Added on', 'Hinzugefügt am', 'Ajouté le', 'Añadido el', 'Adicionado em', 'Aggiunto il', 'Toegevoegd op'];
		foreach ($markers as $marker) {
			$pos = mb_stripos($typeLine, $marker, 0, 'UTF-8');
			if ($pos !== false) {
				return trim(mb_substr($typeLine, $pos + mb_strlen($marker, 'UTF-8'), null, 'UTF-8'), " \t:;|-");
			}
		}
		// Older blocks: date follows the last pipe.
		if (str_contains($typeLine, '|')) {
			$parts = explode('|', $typeLine);
			$last = trim((string)end($parts));
			if (preg_match('/\d{4}/', $last) === 1) {
				return $last;
			}
		}
		return '';
	}

	/**
	 * Best-effort parse of the raw date. Kindle provides no timezone, so the
	 * result is only ever a hint and is labelled timezone-unknown upstream.
	 */
	private function parseDateBestEffort(string $dateRaw): ?string
	{
		if ($dateRaw === '') {
			return null;
		}
		$clean = preg_replace('/\s+/u', ' ', $dateRaw) ?? $dateRaw;
		// English month names (Kindle's most common output).
		$months = [
			'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
			'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
		];
		if (preg_match('/([A-Za-z]+)\s+(\d{1,2}),\s*(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AP]M)?/u', $clean, $m) === 1) {
			$month = $months[mb_strtolower($m[1], 'UTF-8')] ?? null;
			if ($month !== null) {
				$hour = (int)$m[4];
				$ampm = mb_strtoupper($m[7] ?? '', 'UTF-8');
				if ($ampm === 'PM' && $hour < 12) {
					$hour += 12;
				} elseif ($ampm === 'AM' && $hour === 12) {
					$hour = 0;
				}
				return sprintf('%04d-%02d-%02dT%02d:%02d:%02d', (int)$m[3], $month, (int)$m[2], $hour, (int)$m[5], (int)($m[6] ?? 0));
			}
		}
		// Numeric fallback DD.MM.YYYY HH:MM (German style).
		if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})\s+(\d{1,2}):(\d{2})/u', $clean, $m) === 1) {
			return sprintf('%04d-%02d-%02dT%02d:%02d:00', (int)$m[3], (int)$m[2], (int)$m[1], (int)$m[4], (int)$m[5]);
		}
		// German-style day.Month-name year time (other locales stay unparsed but raw is kept).
		$germanMonths = [
			'januar' => 1, 'februar' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6,
			'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12,
		];
		if (preg_match('/(\d{1,2})\.?\s+([A-Za-zÄÖÜäöüß]+)\s+(\d{4})\s+(\d{1,2}):(\d{2})/u', $clean, $m) === 1) {
			$month = $germanMonths[mb_strtolower($m[2], 'UTF-8')] ?? null;
			if ($month !== null) {
				return sprintf('%04d-%02d-%02dT%02d:%02d:00', (int)$m[3], $month, (int)$m[1], (int)$m[4], (int)$m[5]);
			}
		}
		return null;
	}

	private function highlightsOverlapOrContain(array $a, array $b): bool
	{
		$aStart = $a['locationStart'] ?? null;
		$aEnd = $a['locationEnd'] ?? $aStart;
		$bStart = $b['locationStart'] ?? null;
		$bEnd = $b['locationEnd'] ?? $bStart;
		if ($aStart === null || $bStart === null) {
			// Fall back to text containment when no location exists.
			$aText = trim((string)$a['content']);
			$bText = trim((string)$b['content']);
			return $aText !== '' && $bText !== '' && $aText !== $bText
				&& (str_contains($aText, $bText) || str_contains($bText, $aText));
		}
		return $aStart <= $bEnd && $bStart <= $aEnd;
	}

	private function noteBelongsToHighlight(array $note, array $highlight): bool
	{
		$noteStart = $note['locationStart'] ?? null;
		$hlStart = $highlight['locationStart'] ?? null;
		$hlEnd = $highlight['locationEnd'] ?? $hlStart;
		if ($noteStart === null || $hlStart === null) {
			return false;
		}
		return $noteStart >= $hlStart && $noteStart <= $hlEnd;
	}
}
