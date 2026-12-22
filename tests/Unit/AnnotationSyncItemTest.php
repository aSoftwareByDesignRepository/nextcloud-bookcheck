<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\AnnotationSyncItem;
use PHPUnit\Framework\TestCase;

/** FM-08 / AC-08-2: client sync item identity and operation validation. */
final class AnnotationSyncItemTest extends TestCase
{
	public function testUuidIsTheIdempotencyIdentity(): void
	{
		self::assertSame('dev-A:evt-1', AnnotationSyncItem::uuid(['uuid' => ' dev-A:evt-1 ']));
		self::assertSame('a1b2c3d4e5f6', AnnotationSyncItem::uuid(['uuid' => 'a1b2c3d4e5f6']));
		foreach (['', '   ', null, 42, str_repeat('x', 65), 'has space', 'bad/uuid', 'bad<uuid>'] as $bad) {
			self::assertNull(AnnotationSyncItem::uuid(['uuid' => $bad]), var_export($bad, true));
		}
	}

	public function testOpDefaultsToUpsertAndOnlyDeleteIsSpecial(): void
	{
		self::assertSame('upsert', AnnotationSyncItem::op([]));
		self::assertSame('upsert', AnnotationSyncItem::op(['op' => 'merge']));
		self::assertSame('delete', AnnotationSyncItem::op(['op' => 'delete']));
	}

	public function testBaseRevisionIsOptionalAndClamped(): void
	{
		self::assertNull(AnnotationSyncItem::baseUpdatedAt([]));
		self::assertNull(AnnotationSyncItem::baseUpdatedAt(['baseUpdatedAt' => 'later']));
		self::assertSame(0, AnnotationSyncItem::baseUpdatedAt(['baseUpdatedAt' => -5]));
		self::assertSame(1700000000, AnnotationSyncItem::baseUpdatedAt(['baseUpdatedAt' => '1700000000']));
	}

	public function testBatchCapIsBounded(): void
	{
		self::assertSame(100, AnnotationSyncItem::MAX_ITEMS);
	}
}
