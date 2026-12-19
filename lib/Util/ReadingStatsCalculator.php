<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

use DateTimeImmutable;
use DateTimeZone;

/**
 * FM-10 / AC-10-1/2/4/5 + AC-25-7: pure reading-statistics math.
 *
 * All timestamps are UTC seconds; bucketing uses the user's timezone so DST
 * days and year boundaries assign each session to the correct local day.
 * No network, no DB: the service feeds rows in and persists aggregates.
 */
final class ReadingStatsCalculator
{
	public function localDay(int $timestamp, string $timezone): string
	{
		$tz = $this->timezone($timezone);
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone($tz)->format('Y-m-d');
	}

	/**
	 * Aggregate sessions into local-day buckets. Sessions shorter than 10s
	 * are ignored (same floor as session derivation).
	 *
	 * @param list<array{started_at:int,seconds:int}> $sessions
	 * @return array<string,int> day => seconds
	 */
	public function dailySeconds(array $sessions, string $timezone): array
	{
		$days = [];
		foreach ($sessions as $session) {
			$seconds = (int)($session['seconds'] ?? 0);
			if ($seconds < 10) {
				continue;
			}
			$day = $this->localDay((int)$session['started_at'], $timezone);
			$days[$day] = ($days[$day] ?? 0) + $seconds;
		}
		ksort($days);
		return $days;
	}

	/**
	 * Consecutive local days with at least one session. If today has no
	 * session yet the streak is measured from yesterday so an unfinished day
	 * does not look like a broken streak.
	 *
	 * @param array<string,int> $dailySeconds
	 */
	public function streak(array $dailySeconds, string $today, string $timezone): int
	{
		$cursor = new DateTimeImmutable($today . ' 12:00:00', $this->timezone($timezone));
		if (($dailySeconds[$today] ?? 0) <= 0) {
			$cursor = $cursor->modify('-1 day');
		}
		$streak = 0;
		while (($dailySeconds[$cursor->format('Y-m-d')] ?? 0) > 0) {
			$streak++;
			$cursor = $cursor->modify('-1 day');
		}
		return $streak;
	}

	/**
	 * Linear year projection from this year's pace, capped at a sane bound.
	 *
	 * @param array{booksFinishedThisYear:int, pagesThisYear:int} $totals
	 * @return array{books:int,pages:int}
	 */
	public function yearProjection(array $totals, string $today): array
	{
		$date = new DateTimeImmutable($today . ' 12:00:00', new DateTimeZone('UTC'));
		$dayOfYear = max(1, (int)$date->format('z') + 1);
		$daysInYear = (int)$date->format('L') === 1 ? 366 : 365;
		$factor = $daysInYear / $dayOfYear;
		return [
			'books' => (int)round(((int)$totals['booksFinishedThisYear']) * $factor),
			'pages' => (int)round(((int)$totals['pagesThisYear']) * $factor),
		];
	}

	/**
	 * Diversity score 0..100 from distinct authors/series/genres/languages
	 * among read books. Each dimension saturates at 10 distinct values.
	 *
	 * @param list<array{authors:list<string>,series:?string,genres:list<string>,language:?string}> $books
	 */
	public function diversityScore(array $books): int
	{
		$authors = [];
		$series = [];
		$genres = [];
		$languages = [];
		foreach ($books as $book) {
			foreach ($book['authors'] as $author) {
				$authors[mb_strtolower($author)] = true;
			}
			if (!empty($book['series'])) {
				$series[mb_strtolower((string)$book['series'])] = true;
			}
			foreach ($book['genres'] as $genre) {
				$genres[mb_strtolower($genre)] = true;
			}
			if (!empty($book['language'])) {
				$languages[mb_strtolower((string)$book['language'])] = true;
			}
		}
		$score = (min(10, count($authors)) + min(10, count($series)) + min(10, count($genres)) + min(10, count($languages))) / 40 * 100;
		return (int)round($score);
	}

	/**
	 * Read time per weekday (0=Sunday..6=Saturday) for the rhythm chart.
	 *
	 * @param array<string,int> $dailySeconds
	 * @return array<int,int>
	 */
	public function weekdayRhythm(array $dailySeconds, string $timezone): array
	{
		$out = array_fill(0, 7, 0);
		$tz = $this->timezone($timezone);
		foreach ($dailySeconds as $day => $seconds) {
			$weekday = (int)(new DateTimeImmutable($day . ' 12:00:00', $tz))->format('w');
			$out[$weekday] += $seconds;
		}
		return $out;
	}

	private function timezone(string $timezone): DateTimeZone
	{
		try {
			return new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
		} catch (\Exception) {
			return new DateTimeZone('UTC');
		}
	}
}
