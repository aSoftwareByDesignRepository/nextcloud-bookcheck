<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\KindleClippingsParser;
use PHPUnit\Framework\TestCase;

/**
 * AC-08-7…9 / NFR-37 / D-BKC-018: clippings fixture corpus.
 */
final class KindleClippingsParserTest extends TestCase
{
	private KindleClippingsParser $p;

	protected function setUp(): void
	{
		$this->p = new KindleClippingsParser();
	}

	private function block(string $titleAuthor, string $typeLine, string $content): string
	{
		return $titleAuthor . "\n" . $typeLine . "\n" . $content . "\n==========\n";
	}

	public function testBomCrlfEnglishHighlight(): void
	{
		$raw = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $this->block(
			'The Hobbit (J.R.R. Tolkien)',
			'- Your Highlight on page 12 | Location 123-125 | Added on Monday, January 1, 2024 10:00:00 PM',
			'In a hole in the ground there lived a hobbit.',
		));
		$result = $this->p->parse($raw);
		self::assertSame(1, $result['stats']['entries']);
		$entry = $result['entries'][0];
		self::assertSame('The Hobbit', $entry['title']);
		self::assertSame('J.R.R. Tolkien', $entry['author']);
		self::assertSame('highlight', $entry['kind']);
		self::assertSame('12', $entry['pageRaw']);
		self::assertSame(12, $entry['page']);
		self::assertSame(123, $entry['locationStart']);
		self::assertSame(125, $entry['locationEnd']);
		self::assertSame('In a hole in the ground there lived a hobbit.', $entry['content']);
		self::assertSame('timezone-unknown', $entry['dateCertainty'], 'Kindle dates have no timezone');
		self::assertStringStartsWith('2024-01-01T22:00:00', (string)$entry['dateParsed']);
	}

	public function testTitleWithParenthesesAndAuthorInLastGroup(): void
	{
		$result = $this->p->parse($this->block(
			'Dune (Deluxe Edition) (Frank Herbert)',
			'- Your Highlight on page 4 | Location 40-42 | Added on Monday, January 1, 2024 10:00:00 PM',
			'Fear is the mind-killer.',
		));
		self::assertSame('Dune (Deluxe Edition)', $result['entries'][0]['title']);
		self::assertSame('Frank Herbert', $result['entries'][0]['author']);
	}

	public function testMissingAuthorHeader(): void
	{
		$result = $this->p->parse($this->block(
			'Unknown Book Without Author',
			'- Your Highlight on page 1 | Location 1-2 | Added on Monday, January 1, 2024 10:00:00 PM',
			'text',
		));
		self::assertSame('Unknown Book Without Author', $result['entries'][0]['title']);
		self::assertSame('', $result['entries'][0]['author']);
	}

	public function testGermanHeader(): void
	{
		$result = $this->p->parse($this->block(
			'Der Prozess (Franz Kafka)',
			'- Ihre Markierung auf Seite 7 | Position 77-79 | Hinzugefügt am Montag, 1. Januar 2024 22:00:00',
			'Jemand mußte Josef K. verleumdet haben.',
		));
		$entry = $result['entries'][0];
		self::assertSame('highlight', $entry['kind']);
		self::assertSame('7', $entry['pageRaw']);
		self::assertSame(77, $entry['locationStart']);
		self::assertSame(79, $entry['locationEnd']);
		self::assertSame('timezone-unknown', $entry['dateCertainty']);
	}

	public function testFrenchAndLegacyLocNotation(): void
	{
		$result = $this->p->parse($this->block(
			'Les Misérables (Victor Hugo)',
			'- Votre surlignement à la page 3 | Emplacement 33-35 | Ajouté le lundi 1 janvier 2024',
			' texte ',
		) . $this->block(
			'Old Format Book (Old Author)',
			'- Highlight Loc. 200-25 | Added on Monday, January 1, 2024 10:00:00 PM',
			'legacy content',
		));
		self::assertSame(2, $result['stats']['entries']);
		self::assertSame('highlight', $result['entries'][0]['kind']);
		self::assertSame(33, $result['entries'][0]['locationStart']);
		self::assertSame('highlight', $result['entries'][1]['kind']);
		self::assertSame(200, $result['entries'][1]['locationStart']);
		self::assertSame(225, $result['entries'][1]['locationEnd'], 'abbreviated end 25 expands to 225');
	}

	public function testRomanPageIsKeptRawWithoutNumericPage(): void
	{
		$result = $this->p->parse($this->block(
			'Book (Author)',
			'- Your Highlight on page xii | Location 10-12 | Added on Monday, January 1, 2024 10:00:00 PM',
			'text',
		));
		self::assertSame('xii', $result['entries'][0]['pageRaw']);
		self::assertNull($result['entries'][0]['page']);
	}

	public function testNoteAndBookmarkKinds(): void
	{
		$result = $this->p->parse(
			$this->block('Book (Author)', '- Your Note on page 2 | Location 20 | Added on Monday, January 1, 2024 10:00:00 PM', 'my note')
			. $this->block('Book (Author)', '- Your Bookmark on page 3 | Location 30 | Added on Monday, January 1, 2024 10:00:00 PM', '')
		);
		self::assertSame('note', $result['entries'][0]['kind']);
		self::assertSame('bookmark', $result['entries'][1]['kind']);
	}

	public function testClippingLimitNoticeIsSkippedNeverStoredAsQuote(): void
	{
		$result = $this->p->parse($this->block(
			'Book (Author)',
			'- Your Highlight on page 2 | Location 20 | Added on Monday, January 1, 2024 10:00:00 PM',
			"You have reached the clipping limit for this item.",
		));
		self::assertSame(0, $result['stats']['entries']);
		self::assertSame(1, $result['stats']['limitNotices']);
	}

	public function testMalformedBlocksAreCountedNotFatal(): void
	{
		$raw = "only a title line\n==========\n" . $this->block(
			'Good Book (Author)',
			'- Your Highlight on page 1 | Location 1 | Added on Monday, January 1, 2024 10:00:00 PM',
			'good',
		);
		$result = $this->p->parse($raw);
		self::assertSame(1, $result['stats']['malformed']);
		self::assertSame(1, $result['stats']['entries']);
	}

	public function testEntryCapTruncatesWithReport(): void
	{
		$raw = '';
		for ($i = 1; $i <= 5; $i++) {
			$raw .= $this->block('Book (Author)', '- Your Highlight on page 1 | Location ' . $i . ' | Added on Monday, January 1, 2024 10:00:00 PM', 'c' . $i);
		}
		$result = $this->p->parse($raw, KindleClippingsParser::DEFAULT_MAX_BYTES, 3);
		self::assertSame(3, $result['stats']['entries']);
		self::assertTrue($result['stats']['truncated']);
	}

	public function testBooksGroupedByNormalizedTitleAuthor(): void
	{
		$raw = $this->block('The  Hobbit (J.R.R. Tolkien)', '- Your Highlight on page 1 | Location 1 | Added on Monday, January 1, 2024 10:00:00 PM', 'a')
			. $this->block('the hobbit (J.R.R. TOLKIEN)', '- Your Highlight on page 1 | Location 2 | Added on Monday, January 1, 2024 10:00:00 PM', 'b');
		$result = $this->p->parse($raw);
		self::assertCount(1, $result['books']);
	}

	public function testDuplicateFingerprintsAreSkippedInPreview(): void
	{
		$raw = $this->block('Book (Author)', '- Your Highlight on page 1 | Location 5 | Added on Monday, January 1, 2024 10:00:00 PM', 'same text')
			. $this->block('Book (Author)', '- Your Highlight on page 1 | Location 5 | Added on Tuesday, January 2, 2024 10:00:00 PM', 'same text');
		$result = $this->p->parse($raw);
		$grouped = $this->p->groupBookEntries($result['entries']);
		self::assertSame(1, $grouped['duplicates']);
		self::assertCount(1, $grouped['keep']);
	}

	public function testOverlappingHighlightsMergeKeepingLonger(): void
	{
		$entries = [
			$this->entry('highlight', 'short', 100, 120),
			$this->entry('highlight', 'a much longer highlight text', 110, 130),
		];
		$grouped = $this->p->groupBookEntries($entries);
		self::assertSame(1, $grouped['merged']);
		self::assertCount(1, $grouped['keep']);
		self::assertSame('a much longer highlight text', $grouped['keep'][0]['content']);
	}

	public function testNoteAttachesToContainingHighlight(): void
	{
		$entries = [
			$this->entry('highlight', 'highlight text', 100, 120),
			$this->entry('note', 'my note', 115, 115),
		];
		$grouped = $this->p->groupBookEntries($entries);
		self::assertSame(1, $grouped['notesAttached']);
		self::assertSame(0, $grouped['standaloneNotes']);
		self::assertCount(1, $grouped['keep']);
		self::assertCount(1, $grouped['keep'][0]['attachedNotes']);
	}

	public function testNoteOutsideAnyHighlightStaysStandalone(): void
	{
		$entries = [
			$this->entry('highlight', 'highlight text', 100, 120),
			$this->entry('note', 'far away note', 300, 300),
		];
		$grouped = $this->p->groupBookEntries($entries);
		self::assertSame(0, $grouped['notesAttached']);
		self::assertSame(1, $grouped['standaloneNotes']);
		self::assertCount(2, $grouped['keep']);
	}

	/** @return array<string,mixed> */
	private function entry(string $kind, string $content, int $start, int $end): array
	{
		return [
			'kind' => $kind,
			'title' => 'Book',
			'author' => 'Author',
			'pageRaw' => '',
			'page' => null,
			'locationRaw' => $start . '-' . $end,
			'locationStart' => $start,
			'locationEnd' => $end,
			'dateRaw' => 'Monday, January 1, 2024 10:00:00 PM',
			'dateParsed' => null,
			'dateCertainty' => null,
			'content' => $content,
			'block' => 0,
			'warnings' => [],
		];
	}
}
