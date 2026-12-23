<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-20: strict story-guide schema (pure).
 *
 * The model output is untrusted data: only known keys survive, every string is
 * plain text (tags stripped, control characters removed, length-capped), and
 * an invalid document stores no partial guide. Views call visibleAt() so a
 * stored guide is still filtered by the reader's progress.
 */
final class StoryGuideSchema
{
	public const VERSION = 1;
	public const MAX_ENTRIES = 500;
	public const MAX_TEXT = 4000;
	public const MAX_FACTS_PER_CHAPTER = 50;

	public const ENTRY_KEYS = [
		'characters' => ['name', 'description', 'firstAppearanceChapter'],
		'places' => ['name', 'description', 'firstAppearanceChapter'],
		'terms' => ['name', 'description', 'firstAppearanceChapter'],
	];

	/**
	 * @return array{ok:bool,guide:?array<string,mixed>,errors:list<string>}
	 */
	public static function validate(mixed $data): array
	{
		if (!is_array($data)) {
			return ['ok' => false, 'guide' => null, 'errors' => ['not_an_object']];
		}
		$errors = [];
		$guide = ['version' => self::VERSION];
		foreach (array_keys(self::ENTRY_KEYS) as $group) {
			$entries = [];
			$raw = $data[$group] ?? [];
			if (!is_array($raw)) {
				$errors[] = $group . ':not_a_list';
				$raw = [];
			}
			foreach (array_slice($raw, 0, self::MAX_ENTRIES) as $entry) {
				if (!is_array($entry)) {
					$errors[] = $group . ':bad_entry';
					continue;
				}
				$name = self::text($entry['name'] ?? '', 255);
				if ($name === '') {
					$errors[] = $group . ':missing_name';
					continue;
				}
				$entries[] = [
					'name' => $name,
					'description' => self::text($entry['description'] ?? '', self::MAX_TEXT),
					'firstAppearanceChapter' => max(0, (int)($entry['firstAppearanceChapter'] ?? 0)),
				];
			}
			$guide[$group] = $entries;
		}

		$relations = [];
		foreach (array_slice(is_array($data['relationships'] ?? null) ? $data['relationships'] : [], 0, self::MAX_ENTRIES) as $relation) {
			if (!is_array($relation)) {
				$errors[] = 'relationships:bad_entry';
				continue;
			}
			$from = self::text($relation['from'] ?? '', 255);
			$to = self::text($relation['to'] ?? '', 255);
			if ($from === '' || $to === '') {
				$errors[] = 'relationships:missing_name';
				continue;
			}
			$relations[] = [
				'from' => $from,
				'to' => $to,
				'description' => self::text($relation['description'] ?? '', self::MAX_TEXT),
				'firstAppearanceChapter' => max(0, (int)($relation['firstAppearanceChapter'] ?? 0)),
			];
		}
		$guide['relationships'] = $relations;

		$summaries = [];
		foreach (array_slice(is_array($data['chapterSummaries'] ?? null) ? $data['chapterSummaries'] : [], 0, 2000) as $summary) {
			if (!is_array($summary)) {
				continue;
			}
			$text = self::text($summary['summary'] ?? '', self::MAX_TEXT);
			if ($text === '') {
				continue;
			}
			$summaries[] = ['chapter' => max(0, (int)($summary['chapter'] ?? 0)), 'summary' => $text];
		}
		$guide['chapterSummaries'] = $summaries;

		$facts = [];
		foreach (array_slice(is_array($data['chapterFacts'] ?? null) ? $data['chapterFacts'] : [], 0, 2000) as $chapterFacts) {
			if (!is_array($chapterFacts)) {
				continue;
			}
			$list = [];
			foreach (array_slice(is_array($chapterFacts['facts'] ?? null) ? $chapterFacts['facts'] : [], 0, self::MAX_FACTS_PER_CHAPTER) as $fact) {
				$value = self::text($fact, self::MAX_TEXT);
				if ($value !== '') {
					$list[] = $value;
				}
			}
			$facts[] = ['chapter' => max(0, (int)($chapterFacts['chapter'] ?? 0)), 'facts' => $list];
		}
		$guide['chapterFacts'] = $facts;

		if (!isset($guide['characters']) || $guide['characters'] === []) {
			$errors[] = 'characters:empty';
		}
		return ['ok' => $errors === [], 'guide' => $errors === [] ? $guide : null, 'errors' => array_values(array_unique($errors))];
	}

	/**
	 * Progress-filtered view. At 20% no entry whose first appearance is a later
	 * chapter survives - the spoiler test asserts exactly this.
	 *
	 * @param array<string,mixed> $guide a validated guide
	 * @return array<string,mixed>
	 */
	public static function visibleAt(array $guide, float $percent, int $chapterCount): array
	{
		$cutoff = SpoilerContext::cutoffChapter($chapterCount, $percent);
		$out = ['cutoffChapter' => $cutoff, 'percent' => max(0.0, min(100.0, $percent))];
		foreach (array_keys(self::ENTRY_KEYS) as $group) {
			$visible = [];
			foreach ((array)($guide[$group] ?? []) as $entry) {
				if ((int)$entry['firstAppearanceChapter'] <= $cutoff) {
					$visible[] = $entry;
				}
			}
			$out[$group] = $visible;
		}
		$visibleNames = [];
		foreach (array_merge($out['characters'], $out['places'], $out['terms']) as $entry) {
			$visibleNames[mb_strtolower($entry['name'])] = true;
		}
		$out['relationships'] = array_values(array_filter((array)($guide['relationships'] ?? []), static function (array $relation) use ($cutoff, $visibleNames): bool {
			return (int)$relation['firstAppearanceChapter'] <= $cutoff
				&& isset($visibleNames[mb_strtolower($relation['from'])], $visibleNames[mb_strtolower($relation['to'])]);
		}));
		$out['chapterSummaries'] = array_values(array_filter((array)($guide['chapterSummaries'] ?? []), static fn(array $entry): bool => (int)$entry['chapter'] <= $cutoff));
		$out['chapterFacts'] = array_values(array_filter((array)($guide['chapterFacts'] ?? []), static fn(array $entry): bool => (int)$entry['chapter'] <= $cutoff));
		return $out;
	}

	/** Plain text only: tags stripped, control chars removed, bounded. */
	public static function text(mixed $value, int $max = self::MAX_TEXT): string
	{
		if (!is_scalar($value)) {
			return '';
		}
		$text = strip_tags((string)$value);
		$text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
		return mb_substr(trim($text), 0, $max);
	}
}
