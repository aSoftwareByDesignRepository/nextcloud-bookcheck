<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\StoryGuideSchema;
use PHPUnit\Framework\TestCase;

final class StoryGuideSchemaTest extends TestCase
{
	/** @return array<string,mixed> */
	private function guide(): array
	{
		return [
			'characters' => [
				['name' => 'Mira', 'description' => 'The <b>hero</b>', 'firstAppearanceChapter' => 0],
				['name' => 'FutureName', 'description' => 'Appears late', 'firstAppearanceChapter' => 8],
			],
			'places' => [
				['name' => 'Harbor', 'description' => 'A port', 'firstAppearanceChapter' => 1],
			],
			'terms' => [],
			'relationships' => [
				['from' => 'Mira', 'to' => 'Harbor', 'description' => 'lives there', 'firstAppearanceChapter' => 1],
				['from' => 'Mira', 'to' => 'FutureName', 'description' => 'meets later', 'firstAppearanceChapter' => 8],
			],
			'chapterSummaries' => [
				['chapter' => 0, 'summary' => 'Start'],
				['chapter' => 8, 'summary' => 'Late summary'],
			],
			'chapterFacts' => [
				['chapter' => 0, 'facts' => ['Mira arrives']],
				['chapter' => 8, 'facts' => ['Future fact']],
			],
		];
	}

	public function testValidGuideIsNormalized(): void
	{
		$result = StoryGuideSchema::validate($this->guide());
		self::assertTrue($result['ok'], implode(',', $result['errors']));
		self::assertSame(StoryGuideSchema::VERSION, $result['guide']['version']);
		self::assertSame('The hero', $result['guide']['characters'][0]['description']);
		self::assertCount(2, $result['guide']['characters']);
	}

	public function testInvalidDocumentsStoreNothing(): void
	{
		self::assertFalse(StoryGuideSchema::validate('nope')['ok']);
		self::assertNull(StoryGuideSchema::validate('nope')['guide']);
		$result = StoryGuideSchema::validate(['characters' => []]);
		self::assertFalse($result['ok']);
		self::assertContains('characters:empty', $result['errors']);
	}

	public function testMalformedEntriesFailValidation(): void
	{
		$data = $this->guide();
		$data['characters'][] = ['description' => 'nameless'];
		$data['characters'][] = 'not-an-entry';
		$result = StoryGuideSchema::validate($data);
		self::assertFalse($result['ok']);
		self::assertNull($result['guide']);
		self::assertContains('characters:bad_entry', $result['errors']);
		self::assertContains('characters:missing_name', $result['errors']);
	}

	public function testTextIsPlainAndBounded(): void
	{
		self::assertSame('alert(1)Hello', StoryGuideSchema::text('<script>alert(1)</script>Hello'));
		self::assertSame('ab', StoryGuideSchema::text('a' . "\x00" . 'b'));
		self::assertSame('abcd', StoryGuideSchema::text('abcdef', 4));
		self::assertSame('', StoryGuideSchema::text(['array']));
	}

	public function testVisibleAtHidesFutureEntries(): void
	{
		$validated = StoryGuideSchema::validate($this->guide());
		$visible = StoryGuideSchema::visibleAt($validated['guide'], 20.0, 10);
		self::assertSame(2, $visible['cutoffChapter']);
		$names = array_column($visible['characters'], 'name');
		self::assertContains('Mira', $names);
		self::assertNotContains('FutureName', $names);
		self::assertSame([], array_values(array_filter($visible['relationships'], static fn(array $r): bool => $r['to'] === 'FutureName')));
		self::assertCount(1, $visible['chapterSummaries']);
		self::assertCount(1, $visible['chapterFacts']);
	}

	public function testVisibleAtShowsEverythingAtTheEnd(): void
	{
		$validated = StoryGuideSchema::validate($this->guide());
		$visible = StoryGuideSchema::visibleAt($validated['guide'], 100.0, 10);
		self::assertContains('FutureName', array_column($visible['characters'], 'name'));
		self::assertCount(2, $visible['chapterSummaries']);
	}
}
