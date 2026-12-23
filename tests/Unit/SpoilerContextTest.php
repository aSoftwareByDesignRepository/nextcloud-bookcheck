<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\SpoilerContext;
use PHPUnit\Framework\TestCase;

final class SpoilerContextTest extends TestCase
{
	/** @return list<array{index:int,title:string,text:string}> */
	private function chapters(int $count = 10): array
	{
		$out = [];
		for ($i = 0; $i < $count; $i++) {
			$out[] = ['index' => $i, 'title' => 'Chapter ' . ($i + 1), 'text' => 'Fact for chapter ' . ($i + 1) . '. DistinctName' . ($i + 1) . ' appears here.'];
		}
		return $out;
	}

	public function testNoFutureChapterTextAtTwentyPercent(): void
	{
		$context = SpoilerContext::upTo($this->chapters(), 20.0);
		self::assertStringContainsString('DistinctName1', $context['text']);
		self::assertStringContainsString('DistinctName2', $context['text']);
		self::assertStringNotContainsString('DistinctName3', $context['text']);
		self::assertStringNotContainsString('DistinctName9', $context['text']);
		self::assertSame(2, $context['cutoffChapter']);
	}

	public function testCutoffChapterBounds(): void
	{
		self::assertSame(-1, SpoilerContext::cutoffChapter(0, 50.0));
		self::assertSame(0, SpoilerContext::cutoffChapter(10, 0.0));
		self::assertSame(2, SpoilerContext::cutoffChapter(10, 20.0));
		self::assertSame(9, SpoilerContext::cutoffChapter(10, 99.9));
		self::assertSame(9, SpoilerContext::cutoffChapter(10, 100.0));
		self::assertSame(9, SpoilerContext::cutoffChapter(10, 150.0));
	}

	public function testPartialChapterIsTruncated(): void
	{
		$chapters = $this->chapters(4);
		$chapters[0]['text'] = str_repeat('A', 100);
		$chapters[1]['text'] = str_repeat('B', 100);
		$context = SpoilerContext::upTo($chapters, 37.5); // exact = 1.5 chapters
		self::assertSame(str_repeat('A', 100), $context['read'][0]['text']);
		self::assertSame(str_repeat('B', 50), $context['read'][1]['text']);
		self::assertCount(2, $context['read']);
	}

	public function testMaxCharsIsBounded(): void
	{
		$chapters = $this->chapters(10);
		foreach ($chapters as &$chapter) {
			$chapter['text'] = str_repeat('x', 1000);
		}
		unset($chapter);
		$context = SpoilerContext::upTo($chapters, 100.0, 2500);
		self::assertLessThanOrEqual(2500, mb_strlen($context['text']));
		self::assertTrue($context['truncated']);
	}

	public function testEmptyBook(): void
	{
		self::assertSame(['read' => [], 'cutoffChapter' => 0, 'text' => '', 'truncated' => false], SpoilerContext::upTo([], 50.0));
	}
}
