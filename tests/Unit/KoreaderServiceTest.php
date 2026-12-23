<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\AnnotationService;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KoreaderService;
use OCA\BookCheck\Service\PreferenceService;
use OCA\BookCheck\Service\ProgressService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class KoreaderServiceTest extends TestCase
{
	private function service(): KoreaderService
	{
		return new KoreaderService(
			$this->createMock(IDBConnection::class),
			$this->createMock(BookService::class),
			$this->createMock(FileAccessService::class),
			$this->createMock(AnnotationService::class),
			$this->createMock(ProgressService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(IntegrationPermissionService::class),
			$this->createMock(AuditService::class),
		);
	}

	public function testClustersSplitAtThirtyMinuteGap(): void
	{
		$events = [
			['t' => 1000, 'page' => 1, 'total' => 100],
			['t' => 1600, 'page' => 2, 'total' => 100],
			['t' => 2501, 'page' => 3, 'total' => 100],
			['t' => 4500, 'page' => 4, 'total' => 100], // 1999 s gap > 1800 -> split
			['t' => 4600, 'page' => 5, 'total' => 100],
		];
		$clusters = $this->service()->clusterEvents($events);
		self::assertCount(2, $clusters);
		self::assertSame(['start' => 1000, 'end' => 2501, 'seconds' => 1501], $clusters[0]);
		self::assertSame(['start' => 4500, 'end' => 4600, 'seconds' => 100], $clusters[1]);
	}

	public function testClusterShorterThanTenSecondsIsIgnored(): void
	{
		$clusters = $this->service()->clusterEvents([
			['t' => 1000, 'page' => null, 'total' => null],
			['t' => 1005, 'page' => null, 'total' => null], // 5 s cluster -> ignored
			['t' => 5000, 'page' => null, 'total' => null],
			['t' => 5100, 'page' => null, 'total' => null], // 100 s cluster -> kept
		]);
		self::assertCount(1, $clusters);
		self::assertSame(5000, $clusters[0]['start']);
	}

	public function testLateEventFillsTheGapAndKeepsOneCluster(): void
	{
		$base = [
			['t' => 1000, 'page' => null, 'total' => null],
			['t' => 1600, 'page' => null, 'total' => null],
			['t' => 3500, 'page' => null, 'total' => null],
			['t' => 4100, 'page' => null, 'total' => null],
		];
		$late = array_merge($base, [['t' => 1700, 'page' => null, 'total' => null]]);
		usort($late, static fn(array $a, array $b): int => $a['t'] <=> $b['t']);
		self::assertCount(2, $this->service()->clusterEvents($base));
		// The late event bridges the 1900 s gap (1700 -> 3500 = 1800 s), so the
		// recomputed timeline is one continuous session, not a duplicate.
		self::assertCount(1, $this->service()->clusterEvents($late));
	}
}
