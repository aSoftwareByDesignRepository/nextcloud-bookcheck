<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\MatchScore;
use PHPUnit\Framework\TestCase;

/**
 * FM-03 / AC-03-3: documented match score.
 */
final class MatchScoreTest extends TestCase
{
	private MatchScore $m;

	protected function setUp(): void
	{
		$this->m = new MatchScore();
	}

	public function testSameCanonicalIsbnScores95(): void
	{
		$r = $this->m->score(['isbn13' => '9783161484100'], ['isbn13' => '9783161484100']);
		self::assertSame(95, $r['score']);
		self::assertSame(['isbn_same'], $r['reasons']);
	}

	public function testDifferentValidIsbnsScore10(): void
	{
		$r = $this->m->score(
			['isbn13' => '9783161484100', 'title' => 'Same Title', 'authors' => ['A']],
			['isbn13' => '9780306406157', 'title' => 'Same Title', 'authors' => ['A']],
		);
		self::assertSame(10, $r['score'], 'different valid ISBNs override title/author similarity');
	}

	public function testInvalidIsbnNeverContributes(): void
	{
		$r = $this->m->score(
			['isbn13' => '9783161484101', 'title' => 'Exact Title', 'authors' => ['Ann Author']],
			['isbn13' => '9783161484101', 'title' => 'Exact Title', 'authors' => ['Ann Author']],
		);
		self::assertNotSame(95, $r['score']);
		self::assertSame(85, $r['score'], 'title 55 + author 30 with unverified ISBNs ignored');
	}

	public function testProviderIdScores95(): void
	{
		$r = $this->m->score(['providerId' => 'ol:123'], ['providerId' => 'ol:123']);
		self::assertSame(95, $r['score']);
	}

	public function testTitleAuthorYearSeriesComposeTo100(): void
	{
		$r = $this->m->score(
			['title' => 'The Great Book', 'authors' => ['Jane Doe'], 'year' => 2020, 'series' => 'Saga'],
			['title' => 'Great Book', 'authors' => ['jane doe'], 'year' => 2020, 'series' => 'saga'],
		);
		self::assertSame(100, $r['score']);
	}

	public function testTitleNormalizationHandlesSubtitleCaseAndUmlauts(): void
	{
		$r = $this->m->score(['title' => 'Die Prüfung: Band 1'], ['title' => 'die pruefung']);
		self::assertGreaterThanOrEqual(40, $r['score']);
	}

	public function testAuthorOverlapPartial(): void
	{
		$r = $this->m->score(['authors' => ['B', 'A']], ['authors' => ['C', 'A']]);
		self::assertSame(15, $r['score'], 'no first-author match; one of two authors overlaps → half of 30');
	}

	public function testUnrelatedBooksScoreLow(): void
	{
		$r = $this->m->score(['title' => 'Cooking', 'authors' => ['Chef']], ['title' => 'Space Opera', 'authors' => ['Writer']]);
		self::assertLessThan(20, $r['score']);
	}
}
