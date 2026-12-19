<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ClippingsMatcher;
use PHPUnit\Framework\TestCase;

/**
 * FM-08 / AC-08-7: accessible-library-only matching, ambiguity, no auto-create.
 */
final class ClippingsMatcherTest extends TestCase
{
	private ClippingsMatcher $m;

	protected function setUp(): void
	{
		$this->m = new ClippingsMatcher();
	}

	private function entry(string $title, string $author, string $content = 'x'): array
	{
		return [
			'kind' => 'highlight',
			'title' => $title,
			'author' => $author,
			'content' => $content,
			'locationStart' => 1,
			'locationEnd' => 1,
			'dateRaw' => '',
		];
	}

	public function testExactTitleAuthorMatches(): void
	{
		$r = $this->m->match(
			[$this->entry('The Hobbit', 'J.R.R. Tolkien')],
			[['id' => 5, 'title' => 'the hobbit', 'authors' => ['J.R.R. TOLKIEN']]],
		);
		self::assertCount(1, $r['matched']);
		self::assertSame(5, $r['matched'][0]['bookId']);
		self::assertSame([], $r['unmatched']);
	}

	public function testDifferentAuthorDoesNotMatchByTitleAlone(): void
	{
		$r = $this->m->match(
			[$this->entry('The Hobbit', 'Someone Else')],
			[['id' => 5, 'title' => 'The Hobbit', 'authors' => ['J.R.R. Tolkien']]],
		);
		self::assertSame([], $r['matched']);
		self::assertCount(1, $r['unmatched']);
	}

	public function testMultipleCandidatesAreAmbiguousAndRequireChoice(): void
	{
		$r = $this->m->match(
			[$this->entry('Dune', 'Frank Herbert')],
			[
				['id' => 1, 'title' => 'Dune', 'authors' => ['Frank Herbert']],
				['id' => 2, 'title' => 'Dune', 'authors' => ['Frank Herbert']],
			],
		);
		self::assertSame([], $r['matched']);
		self::assertCount(1, $r['ambiguous']);
		self::assertSame([1, 2], $r['ambiguous'][0]['candidateBookIds']);
	}

	public function testMissingAuthorUsesTitleOnlyButStaysAmbiguousWhenMultiple(): void
	{
		$one = $this->m->match(
			[$this->entry('Solo Book', '')],
			[['id' => 9, 'title' => 'Solo Book', 'authors' => ['X']]],
		);
		self::assertSame(9, $one['matched'][0]['bookId']);

		$two = $this->m->match(
			[$this->entry('Solo Book', 'Unknown')],
			[
				['id' => 9, 'title' => 'Solo Book', 'authors' => ['X']],
				['id' => 10, 'title' => 'Solo Book', 'authors' => ['Y']],
			],
		);
		self::assertCount(1, $two['ambiguous']);
	}

	public function testUnmatchedNeverCreatesBooks(): void
	{
		$r = $this->m->match([$this->entry('Not In Library', 'Nobody')], []);
		self::assertSame([], $r['matched']);
		self::assertCount(1, $r['unmatched']);
	}
}
