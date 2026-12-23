<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\HardcoverMapper;
use PHPUnit\Framework\TestCase;

final class HardcoverMapperTest extends TestCase
{
	public function testTokenNormalizationStripsBearer(): void
	{
		self::assertSame('abc123', HardcoverMapper::normalizeToken('  Bearer abc123  '));
		self::assertSame('abc123', HardcoverMapper::normalizeToken('abc123'));
		self::assertSame('', HardcoverMapper::normalizeToken('Bearer '));
	}

	public function testMatchingOrderIsFixedAndSkipsTried(): void
	{
		$available = ['cached' => true, 'provider_id' => true, 'isbn13' => true, 'isbn10' => false, 'title_author' => true];
		self::assertSame('cached', HardcoverMapper::nextStrategy($available));
		self::assertSame('provider_id', HardcoverMapper::nextStrategy($available, ['cached']));
		self::assertSame('isbn13', HardcoverMapper::nextStrategy($available, ['cached', 'provider_id']));
		self::assertSame('title_author', HardcoverMapper::nextStrategy($available, ['cached', 'provider_id', 'isbn13']));
		self::assertNull(HardcoverMapper::nextStrategy($available, ['cached', 'provider_id', 'isbn13', 'title_author']));
		self::assertSame(HardcoverMapper::MATCH_ORDER, ['cached', 'provider_id', 'isbn13', 'isbn10', 'title_author']);
	}

	public function testStatusMapping(): void
	{
		self::assertSame('reading', HardcoverMapper::hardcoverToCanonicalStatus('Currently Reading'));
		self::assertSame('read', HardcoverMapper::hardcoverToCanonicalStatus('finished'));
		self::assertSame('on_hold', HardcoverMapper::hardcoverToCanonicalStatus('paused'));
		self::assertNull(HardcoverMapper::hardcoverToCanonicalStatus('unknown-status'));
		self::assertNull(HardcoverMapper::canonicalToHardcoverStatus('unread'));
		self::assertSame('reading', HardcoverMapper::canonicalToHardcoverStatus('rereading'));
		self::assertTrue(HardcoverMapper::isEligibleStatus('reading'));
		self::assertFalse(HardcoverMapper::isEligibleStatus('unread'));
	}

	public function testIsbnExtractionNormalizesAndValidatesLength(): void
	{
		$identifiers = ['isbn13' => '978-3-16-148410-0', 'isbn10' => '0-306-40615-2'];
		self::assertSame('9783161484100', HardcoverMapper::isbn($identifiers, 'isbn13'));
		self::assertSame('0306406152', HardcoverMapper::isbn($identifiers, 'isbn10'));
		self::assertNull(HardcoverMapper::isbn(['isbn13' => '123'], 'isbn13'));
		self::assertNull(HardcoverMapper::isbn([], 'isbn13'));
	}

	public function testPrivacyValues(): void
	{
		self::assertSame(1, HardcoverMapper::privacyValue('public'));
		self::assertSame(2, HardcoverMapper::privacyValue('followers'));
		self::assertSame(3, HardcoverMapper::privacyValue('private'));
		self::assertSame(3, HardcoverMapper::privacyValue('anything-else'));
	}

	public function testUpdateInputIncludesProgressOnlyWithPageCount(): void
	{
		$book = ['id' => 1, 'status' => 'reading', 'rating' => 4];
		$progress = ['status' => 'reading', 'percent' => 50.0, 'startedAt' => 1700000000, 'finishedAt' => null];
		$withPages = HardcoverMapper::buildUpdateInput($book, $progress, ['hardcover_book_id' => 9, 'page_count' => 200], 'private');
		self::assertSame(9, $withPages['hardcover_book_id']);
		self::assertSame('reading', $withPages['status']);
		self::assertSame(100, $withPages['progress_pages']);
		self::assertSame(3, $withPages['privacy']);
		self::assertSame(4.0, $withPages['rating']);
		self::assertSame('2023-11-14', $withPages['started_at']);
		self::assertArrayNotHasKey('finished_at', $withPages);

		$noPages = HardcoverMapper::buildUpdateInput($book, $progress, ['hardcover_book_id' => 9, 'page_count' => null], 'public');
		self::assertArrayNotHasKey('progress_pages', $noPages);
		self::assertSame(1, $noPages['privacy']);
	}

	public function testUnreadIsNeverSent(): void
	{
		self::assertSame([], HardcoverMapper::buildUpdateInput(['status' => 'unread'], null, ['hardcover_book_id' => 1], 'private'));
	}

	public function testPullClassification(): void
	{
		$remote = [
			['hardcoverId' => 1, 'title' => 'Fresh', 'isbn13' => '9780000000001', 'status' => 'read', 'progressPages' => 100],
			['hardcoverId' => 2, 'title' => 'Same', 'isbn13' => '9780000000002', 'status' => 'reading'],
			['hardcoverId' => 3, 'title' => 'Clash', 'isbn13' => '9780000000003', 'status' => 'read'],
			['hardcoverId' => 4, 'title' => 'Nobody Has This', 'isbn13' => '9780000000004', 'status' => 'read'],
			['hardcoverId' => 5, 'title' => 'Fresh But Unread', 'isbn13' => '9780000000005', 'status' => 'unread'],
		];
		$byIsbn = [
			'9780000000001' => ['id' => 11, 'status' => 'unread'],
			'9780000000002' => ['id' => 12, 'status' => 'reading'],
			'9780000000003' => ['id' => 13, 'status' => 'reading'],
		];
		$out = HardcoverMapper::classifyPull($remote, $byIsbn, []);
		self::assertCount(1, $out['ready']);
		self::assertSame(11, $out['ready'][0]['localBookId']);
		self::assertCount(1, $out['review']);
		self::assertCount(1, $out['conflicts']);
		self::assertCount(1, $out['unmatched']);
		self::assertCount(1, $out['skipped']);
	}

	public function testGraphqlErrorParsing(): void
	{
		$parsed = HardcoverMapper::parseGraphql(['data' => ['me' => ['id' => 1]], 'errors' => [['message' => 'bad'], 'plain']]);
		self::assertSame(['me' => ['id' => 1]], $parsed['data']);
		self::assertSame(['bad', 'plain'], $parsed['errors']);
	}
}
