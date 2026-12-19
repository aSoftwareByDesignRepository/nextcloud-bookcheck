<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ProgressMerge;
use PHPUnit\Framework\TestCase;

final class ProgressMergeTest extends TestCase
{
	/** @param array<string,mixed> $overrides */
	private function row(array $overrides = []): array
	{
		return array_merge([
			'percent' => null,
			'locator' => null,
			'furthestPercent' => null,
			'furthestLocator' => null,
			'status' => 'unread',
			'startedAt' => null,
			'finishedAt' => null,
			'updatedAt' => 0,
		], $overrides);
	}

	public function testFurthestPercentageWinsOverNewerPosition(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['percent' => 80.0, 'locator' => ['href' => 'keep'], 'updatedAt' => 10]),
			$this->row(['percent' => 20.0, 'locator' => ['href' => 'drop'], 'updatedAt' => 99]),
		);
		$this->assertSame('keep', $merged['winner']);
		$this->assertSame(80.0, $merged['percent']);
		$this->assertSame(['href' => 'keep'], $merged['locator']);
	}

	public function testFurthestWinsWhenItIsAhead(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['percent' => 20.0, 'updatedAt' => 10]),
			$this->row(['percent' => 90.0, 'locator' => ['href' => 'drop'], 'updatedAt' => 5]),
		);
		$this->assertSame('drop', $merged['winner']);
		$this->assertSame(90.0, $merged['percent']);
	}

	public function testTieGoesToTheMoreRecentRow(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['percent' => 50.0, 'updatedAt' => 10]),
			$this->row(['percent' => 50.0, 'locator' => ['href' => 'newer'], 'updatedAt' => 20]),
		);
		$this->assertSame('drop', $merged['winner']);
		$this->assertSame(['href' => 'newer'], $merged['locator']);
	}

	public function testNullPercentagesFallBackToUpdatedAt(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['updatedAt' => 30]),
			$this->row(['updatedAt' => 5]),
		);
		$this->assertSame('keep', $merged['winner']);
		$this->assertNull($merged['percent']);
	}

	public function testFurthestLocatorIsTrackedIndependently(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['percent' => 60.0, 'furthestPercent' => 60.0, 'updatedAt' => 50]),
			$this->row(['percent' => 10.0, 'furthestPercent' => 95.0, 'furthestLocator' => ['href' => 'far'], 'updatedAt' => 5]),
		);
		$this->assertSame(60.0, $merged['percent']);
		$this->assertSame(95.0, $merged['furthestPercent']);
		$this->assertSame(['href' => 'far'], $merged['furthestLocator']);
	}

	public function testReadIsNeverDowngraded(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['status' => 'read', 'updatedAt' => 1]),
			$this->row(['status' => 'reading', 'updatedAt' => 99]),
		);
		$this->assertSame('read', $merged['status']);
	}

	public function testStartedIsEarliestAndFinishedIsLatest(): void
	{
		$merged = (new ProgressMerge())->merge(
			$this->row(['startedAt' => 200, 'finishedAt' => 500]),
			$this->row(['startedAt' => 100, 'finishedAt' => 900]),
		);
		$this->assertSame(100, $merged['startedAt']);
		$this->assertSame(900, $merged['finishedAt']);
	}

	public function testBothEmptyRowsStayEmpty(): void
	{
		$merged = (new ProgressMerge())->merge($this->row(), $this->row());
		$this->assertNull($merged['percent']);
		$this->assertNull($merged['startedAt']);
		$this->assertSame('unread', $merged['status']);
	}
}
