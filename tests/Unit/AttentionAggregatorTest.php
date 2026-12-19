<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\AttentionAggregator;
use PHPUnit\Framework\TestCase;

/**
 * FM-28 / AC-28-4 / FC-0.4: attention payload contract.
 */
final class AttentionAggregatorTest extends TestCase
{
	private AttentionAggregator $a;

	protected function setUp(): void
	{
		$this->a = new AttentionAggregator();
	}

	public function testEmptyCountsReturnNothing(): void
	{
		self::assertSame([], $this->a->items(['dockReview' => 0, 'requestPending' => 0, 'syncConflict' => 0], true));
	}

	public function testContractShapeAndViewCountZero(): void
	{
		$items = $this->a->items(['dockReview' => 2, 'requestPending' => 0, 'syncConflict' => 0], false);
		self::assertCount(1, $items);
		self::assertSame([
			'kind' => 'dock_review',
			'count' => 2,
			'labelKey' => 'attention.dock_review',
			'severity' => 'info',
			'deepLink' => 'bookcheck.page.library',
			'viewCount' => 0,
		], $items[0]);
	}

	public function testRequestKindIsModeratorOnly(): void
	{
		$counts = ['dockReview' => 0, 'requestPending' => 3, 'syncConflict' => 0];
		self::assertSame([], $this->a->items($counts, false));
		$items = $this->a->items($counts, true);
		self::assertSame('request_pending', $items[0]['kind']);
		self::assertSame(3, $items[0]['count']);
	}

	public function testNegativeCountsAreClamped(): void
	{
		self::assertSame([], $this->a->items(['dockReview' => -5, 'requestPending' => 0, 'syncConflict' => 0], true));
	}

	public function testOrderIsStableAndContainsNoContent(): void
	{
		$items = $this->a->items(['dockReview' => 1, 'requestPending' => 1, 'syncConflict' => 1], true);
		self::assertSame(['request_pending', 'sync_conflict', 'dock_review'], array_column($items, 'kind'));
		foreach ($items as $item) {
			self::assertSame(['kind', 'count', 'labelKey', 'severity', 'deepLink', 'viewCount'], array_keys($item));
			self::assertMatchesRegularExpression('/^bookcheck\.[a-z]+\.[a-z]+$/', $item['deepLink']);
		}
	}
}
