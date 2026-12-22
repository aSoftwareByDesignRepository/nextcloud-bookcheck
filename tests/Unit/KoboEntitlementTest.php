<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\KoboEntitlement;
use PHPUnit\Framework\TestCase;

final class KoboEntitlementTest extends TestCase
{
	public function testEntitlementIdRoundTrips(): void
	{
		$id = KoboEntitlement::idFor(42, 4711);
		self::assertSame($id, KoboEntitlement::idFor(42, 4711));
		self::assertSame(['bookId' => 42, 'fileId' => 4711], KoboEntitlement::parse($id));
	}

	public function testTamperedOrForeignIdsAreRejected(): void
	{
		$id = KoboEntitlement::idFor(42, 4711);
		self::assertNull(KoboEntitlement::parse(substr($id, 0, -1) . (str_ends_with($id, '0') ? '1' : '0')));
		self::assertNull(KoboEntitlement::parse('bkc-42-4711-deadbeef'));
		self::assertNull(KoboEntitlement::parse('bkc-0-4711-00000000'));
		self::assertNull(KoboEntitlement::parse('not-an-id'));
		self::assertNull(KoboEntitlement::parse(''));
	}

	public function testDeliverableFormats(): void
	{
		self::assertTrue(KoboEntitlement::isDeliverable('epub'));
		self::assertTrue(KoboEntitlement::isDeliverable('KEPUB'));
		self::assertFalse(KoboEntitlement::isDeliverable('pdf'));
		self::assertFalse(KoboEntitlement::isDeliverable('cbz'));
		self::assertFalse(KoboEntitlement::isDeliverable('mobi'));
	}

	public function testStatusMappingIsSymmetricForKnownStates(): void
	{
		self::assertSame('reading', KoboEntitlement::canonicalStatus('Reading'));
		self::assertSame('read', KoboEntitlement::canonicalStatus('Finished'));
		self::assertSame('unread', KoboEntitlement::canonicalStatus('ReadyToRead'));
		self::assertSame('unread', KoboEntitlement::canonicalStatus('something-new'));
		self::assertSame('Reading', KoboEntitlement::koboStatus('reading'));
		self::assertSame('Finished', KoboEntitlement::koboStatus('read'));
		self::assertSame('ReadyToRead', KoboEntitlement::koboStatus('unread'));
	}

	public function testBookmarkAndLocatorRoundTrip(): void
	{
		$locator = ['kind' => 'kobo', 'fileId' => 7, 'fragment' => 'kobo.3.1', 'progression' => 0.25];
		$bookmark = KoboEntitlement::bookmarkFromLocator($locator, 25.0);
		self::assertSame('kobo.3.1', $bookmark['Location']['Value']);
		self::assertSame(25.0, $bookmark['ProgressPercent']);

		$back = KoboEntitlement::locatorFromBookmark($bookmark, 7, 'kobo-1', 1700000000);
		self::assertSame('kobo', $back['kind']);
		self::assertSame(7, $back['fileId']);
		self::assertSame('kobo.3.1', $back['fragment']);
		self::assertSame(0.25, $back['progression']);
		self::assertSame('kobo-1', $back['deviceId']);
		self::assertSame(1700000000, $back['clientTimestamp']);
	}

	public function testBookmarkWithoutPercentFallsBackToProgression(): void
	{
		$bookmark = KoboEntitlement::bookmarkFromLocator(['progression' => 0.5], null);
		self::assertSame('progression.0.500000', $bookmark['Location']['Value']);
		self::assertSame(0.0, $bookmark['ProgressPercent']);
	}

	public function testKepubCacheKeyChangesWithEtagAndSettings(): void
	{
		$a = KoboEntitlement::kepubCacheKey(1, 'etag-a', false);
		self::assertSame($a, KoboEntitlement::kepubCacheKey(1, 'etag-a', false));
		self::assertNotSame($a, KoboEntitlement::kepubCacheKey(1, 'etag-b', false));
		self::assertNotSame($a, KoboEntitlement::kepubCacheKey(1, 'etag-a', true));
		self::assertNotSame($a, KoboEntitlement::kepubCacheKey(2, 'etag-a', false));
	}
}
