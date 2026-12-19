<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReadingStatsCalculator;
use PHPUnit\Framework\TestCase;

/**
 * FM-10 / AC-10-1/2 + AC-25-7: aggregation, timezone/DST, streaks, projection.
 */
final class ReadingStatsCalculatorTest extends TestCase
{
	private ReadingStatsCalculator $c;

	protected function setUp(): void
	{
		$this->c = new ReadingStatsCalculator();
	}

	public function testSessionBucketedToLocalDay(): void
	{
		// 2024-03-10 23:30 UTC is 2024-03-11 00:30 in Europe/Berlin (CET+1).
		$ts = (new \DateTimeImmutable('2024-03-10 23:30:00', new \DateTimeZone('UTC')))->getTimestamp();
		self::assertSame('2024-03-11', $this->c->localDay($ts, 'Europe/Berlin'));
		self::assertSame('2024-03-10', $this->c->localDay($ts, 'UTC'));
	}

	public function testDstSpringForwardDayStillBucketsCorrectly(): void
	{
		// Europe/Berlin 2024-03-31: 02:00 -> 03:00 (23-hour day).
		$before = (new \DateTimeImmutable('2024-03-31 00:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$after = (new \DateTimeImmutable('2024-03-31 23:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$daily = $this->c->dailySeconds([
			['started_at' => $before, 'seconds' => 600],
			['started_at' => $after, 'seconds' => 600],
		], 'Europe/Berlin');
		self::assertSame(['2024-03-31' => 1200], $daily);
	}

	public function testDstFallBackDayStillBucketsCorrectly(): void
	{
		// Europe/Berlin 2024-10-27: 03:00 -> 02:00 (25-hour day).
		$first = (new \DateTimeImmutable('2024-10-27 01:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$second = (new \DateTimeImmutable('2024-10-27 22:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$daily = $this->c->dailySeconds([
			['started_at' => $first, 'seconds' => 300],
			['started_at' => $second, 'seconds' => 300],
		], 'Europe/Berlin');
		self::assertSame(['2024-10-27' => 600], $daily);
	}

	public function testShortSessionsAreIgnored(): void
	{
		$daily = $this->c->dailySeconds([['started_at' => 1700000000, 'seconds' => 9]], 'UTC');
		self::assertSame([], $daily);
	}

	public function testStreakCountsConsecutiveDaysFromToday(): void
	{
		$daily = ['2024-01-01' => 60, '2024-01-02' => 60, '2024-01-03' => 60];
		self::assertSame(3, $this->c->streak($daily, '2024-01-03', 'UTC'));
	}

	public function testStreakFromYesterdayWhenTodayNotYetRead(): void
	{
		$daily = ['2024-01-01' => 60, '2024-01-02' => 60];
		self::assertSame(2, $this->c->streak($daily, '2024-01-03', 'UTC'));
	}

	public function testStreakResetsOnGap(): void
	{
		$daily = ['2024-01-01' => 60, '2024-01-03' => 60];
		self::assertSame(1, $this->c->streak($daily, '2024-01-03', 'UTC'));
	}

	public function testStreakAcrossYearBoundary(): void
	{
		$daily = ['2023-12-31' => 60, '2024-01-01' => 60];
		self::assertSame(2, $this->c->streak($daily, '2024-01-01', 'UTC'));
	}

	public function testYearProjectionMidYear(): void
	{
		// July 2 is day 184 of 366 in a leap year; half of 20 books ≈ 40.
		$projection = $this->c->yearProjection(['booksFinishedThisYear' => 20, 'pagesThisYear' => 4000], '2024-07-02');
		self::assertGreaterThanOrEqual(39, $projection['books']);
		self::assertLessThanOrEqual(40, $projection['books']);
		self::assertGreaterThanOrEqual(7900, $projection['pages']);
	}

	public function testDiversitySaturates(): void
	{
		$books = [];
		for ($i = 0; $i < 12; $i++) {
			$books[] = ['authors' => ['Author ' . $i], 'series' => 'S' . $i, 'genres' => ['G' . $i], 'language' => 'lang' . $i];
		}
		self::assertSame(100, $this->c->diversityScore($books));
		self::assertSame(0, $this->c->diversityScore([]));
	}

	public function testWeekdayRhythm(): void
	{
		// 2024-01-01 is a Monday (w=1).
		$rhythm = $this->c->weekdayRhythm(['2024-01-01' => 120], 'UTC');
		self::assertSame(120, $rhythm[1]);
		self::assertSame(0, $rhythm[0]);
	}
}
