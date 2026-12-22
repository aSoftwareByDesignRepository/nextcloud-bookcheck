<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\SyncCursor;
use PHPUnit\Framework\TestCase;

final class SyncCursorTest extends TestCase {
	public function testRoundTrip(): void {
		$cursor = ['t' => 1700000000, 'u' => 4, 'p' => 9, 'a' => 2, 'c' => 0];
		$this->assertSame($cursor, SyncCursor::decode(SyncCursor::encode($cursor)));
	}

	public function testMalformedCursorRestartsFromZero(): void {
		$this->assertSame(
			['t' => 0, 'u' => 0, 'p' => 0, 'a' => 0, 'c' => 0],
			SyncCursor::decode('not-a-cursor'),
		);
		$this->assertSame(
			['t' => 0, 'u' => 0, 'p' => 0, 'a' => 0, 'c' => 0],
			SyncCursor::decode(base64_encode('{"t":-5,"u":"x","p":-1}')),
		);
	}

	public function testAdvanceWithoutRowsKeepsCursor(): void {
		$cursor = ['t' => 10, 'u' => 1, 'p' => 2, 'a' => 3, 'c' => 4];
		$this->assertSame($cursor, SyncCursor::advance($cursor, ['u' => null, 'p' => null, 'a' => null, 'c' => null]));
	}

	public function testAdvanceSetsWatermarkAndId(): void {
		$cursor = ['t' => 0, 'u' => 0, 'p' => 0, 'a' => 0, 'c' => 0];
		$next = SyncCursor::advance($cursor, [
			'u' => ['updatedAt' => 10, 'lastId' => 5],
			'p' => ['updatedAt' => 10, 'lastId' => 2],
			'a' => null,
			'c' => null,
		]);
		$this->assertSame(['t' => 10, 'u' => 5, 'p' => 2, 'a' => 0, 'c' => 0], $next);
	}

	public function testAdvanceNeverSkipsWhenEntitiesDiverge(): void {
		$cursor = ['t' => 0, 'u' => 0, 'p' => 0, 'a' => 0, 'c' => 0];
		// Books reached t=10, progress only t=5: the watermark stops at 5 and
		// the ahead entity's id resets so its t=10 rows are re-read, not skipped.
		$next = SyncCursor::advance($cursor, [
			'u' => ['updatedAt' => 10, 'lastId' => 8],
			'p' => ['updatedAt' => 5, 'lastId' => 3],
			'a' => null,
			'c' => null,
		]);
		$this->assertSame(['t' => 5, 'u' => 0, 'p' => 3, 'a' => 0, 'c' => 0], $next);
	}

	public function testAdvanceAtSameTimestampKeepsHighestId(): void {
		$cursor = ['t' => 10, 'u' => 6, 'p' => 0, 'a' => 0, 'c' => 0];
		$next = SyncCursor::advance($cursor, [
			'u' => ['updatedAt' => 10, 'lastId' => 4],
			'p' => ['updatedAt' => 10, 'lastId' => 1],
			'a' => null,
			'c' => null,
		]);
		$this->assertSame(['t' => 10, 'u' => 6, 'p' => 1, 'a' => 0, 'c' => 0], $next);
	}
}
