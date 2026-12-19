<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\DuplicateMatcher;
use OCA\BookCheck\Util\WorkKey;
use PHPUnit\Framework\TestCase;

final class DuplicateMatcherTest extends TestCase
{
	private function matcher(): DuplicateMatcher
	{
		return new DuplicateMatcher(new WorkKey());
	}

	/**
	 * @param list<string> $authors
	 * @param list<array{type:string,value:string,verified:bool}> $identifiers
	 * @param list<string> $fingerprints
	 */
	private function book(int $id, string $title, array $authors = [], array $identifiers = [], array $fingerprints = []): array
	{
		return ['id' => $id, 'title' => $title, 'authors' => $authors, 'identifiers' => $identifiers, 'fingerprints' => $fingerprints];
	}

	public function testNoDuplicatesMeansNoGroups(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Dune', ['Frank Herbert']),
			$this->book(2, 'Hope Rises', ['David Baldacci']),
			$this->book(3, 'The Hobbit', ['J. R. R. Tolkien']),
		]);
		$this->assertSame([], $groups);
	}

	public function testSameContentFingerprintGroupsEvenWithDifferentTitles(): void
	{
		$fp = str_repeat('a', 64);
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci'], [], [$fp]),
			$this->book(2, 'Hope Rises (2)', ['D. Baldacci'], [], [$fp]),
		]);
		$this->assertCount(1, $groups);
		$this->assertSame(DuplicateMatcher::REASON_FINGERPRINT, $groups[0]['reason']);
		$this->assertSame([1, 2], $groups[0]['books']);
		$this->assertContains(DuplicateMatcher::REASON_FINGERPRINT, $groups[0]['signals']);
	}

	public function testVerifiedIdentifierGroupsEditions(): void
	{
		$isbn = ['type' => 'isbn13', 'value' => '9781035035410', 'verified' => true];
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci'], [$isbn]),
			$this->book(2, 'Hope Rises: A Novel', ['Baldacci, David'], [$isbn]),
		]);
		$this->assertCount(1, $groups);
		$this->assertSame(DuplicateMatcher::REASON_IDENTIFIER, $groups[0]['reason']);
		$this->assertStringContainsString('isbn', $groups[0]['evidence']);
	}

	public function testUnverifiedIdentifierNeverGroups(): void
	{
		$isbn = ['type' => 'isbn13', 'value' => '9781035035410', 'verified' => false];
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci'], [$isbn]),
			$this->book(2, 'Hope Rises', ['David Baldacci'], [$isbn]),
		]);
		// The exact title+author still groups them, but not through the id.
		$this->assertCount(1, $groups);
		$this->assertSame(DuplicateMatcher::REASON_TITLE_AUTHOR, $groups[0]['reason']);
		$this->assertNotContains(DuplicateMatcher::REASON_IDENTIFIER, $groups[0]['signals']);
	}

	public function testExactTitleAndAuthor(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci']),
			$this->book(2, 'hope rises!', ['DAVID BALDACCI']),
		]);
		$this->assertCount(1, $groups);
		$this->assertSame(DuplicateMatcher::REASON_TITLE_AUTHOR, $groups[0]['reason']);
	}

	public function testFuzzyTitleWithCompatibleAuthor(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci']),
			$this->book(2, 'Hope Rises: A Novel', ['David Baldacci']),
		]);
		$this->assertCount(1, $groups);
		$this->assertSame(DuplicateMatcher::REASON_FUZZY_TITLE, $groups[0]['reason']);
	}

	public function testFuzzyTitleWithConflictingAuthorIsRejected(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci']),
			$this->book(2, 'Hope Rises: A Novel', ['Ursula K. Le Guin']),
		]);
		$this->assertSame([], $groups);
	}

	public function testShortTitlesAreNeverFuzzyMatched(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Go', ['Someone']),
			$this->book(2, 'God', ['Someone']),
		]);
		$this->assertSame([], $groups);
	}

	public function testDifferentWorksWithSharedPrefixStayApart(): void
	{
		$groups = $this->matcher()->group([
			$this->book(1, 'Dune', ['Frank Herbert']),
			$this->book(2, 'Dune Messiah', ['Frank Herbert']),
		]);
		$this->assertSame([], $groups);
	}

	public function testClusteringIsTransitive(): void
	{
		$isbnA = ['type' => 'isbn13', 'value' => '9781035035410', 'verified' => true];
		$isbnB = ['type' => 'isbn13', 'value' => '9780593099322', 'verified' => true];
		$groups = $this->matcher()->group([
			$this->book(1, 'Hope Rises', ['David Baldacci'], [$isbnA]),
			$this->book(2, 'Hope Rises', ['David Baldacci'], [$isbnB]),
			$this->book(3, 'Hope Rises', ['David Baldacci']),
		]);
		$this->assertCount(1, $groups);
		$this->assertSame([1, 2, 3], $groups[0]['books']);
		$this->assertContains(DuplicateMatcher::REASON_TITLE_AUTHOR, $groups[0]['signals']);
	}

	public function testSimilarityRanksSubtitleAboveDifferentWork(): void
	{
		$m = $this->matcher();
		$this->assertSame(1.0, $m->titleSimilarity('hope rises', 'hope rises'));
		$this->assertGreaterThanOrEqual(0.82, $m->titleSimilarity('hope rises', 'hope rises a novel'));
		$this->assertLessThan(0.82, $m->titleSimilarity('dune', 'dune messiah'));
		$this->assertSame(0.0, $m->titleSimilarity('', 'dune'));
	}
}
