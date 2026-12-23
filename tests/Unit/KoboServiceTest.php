<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\CollectionService;
use OCA\BookCheck\Service\CoverOverrideService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\IntegrationPermissionService;
use OCA\BookCheck\Service\KepubConverter;
use OCA\BookCheck\Service\KoboService;
use OCA\BookCheck\Service\MetadataExtractionService;
use OCA\BookCheck\Service\PreferenceService;
use OCA\BookCheck\Service\ProgressService;
use OCP\Files\IAppData;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class KoboServiceTest extends TestCase
{
	private function service(): KoboService
	{
		return new KoboService(
			$this->createMock(IDBConnection::class),
			$this->createMock(BookService::class),
			$this->createMock(FileAccessService::class),
			$this->createMock(MetadataExtractionService::class),
			$this->createMock(KepubConverter::class),
			$this->createMock(ProgressService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(CollectionService::class),
			$this->createMock(IntegrationPermissionService::class),
			$this->createMock(AuditService::class),
			$this->createMock(CoverOverrideService::class),
			$this->createMock(IAppData::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	/** @return array<string,mixed> */
	private function prefs(array $overrides = []): array
	{
		return array_merge(KoboService::DEFAULT_PREFS, $overrides);
	}

	public function testKepubSourceIsServedAsIs(): void
	{
		$plan = $this->service()->deliveryPlan($this->prefs(), 'kepub', 1024);
		self::assertFalse($plan['convert']);
		self::assertNull($plan['warning']);
	}

	public function testEpubConvertsWhenEnabled(): void
	{
		$plan = $this->service()->deliveryPlan($this->prefs(['convertKepub' => true]), 'epub', 1024);
		self::assertTrue($plan['convert']);
		self::assertNull($plan['warning']);
	}

	public function testTwoWayProgressForcesKepub(): void
	{
		$plan = $this->service()->deliveryPlan($this->prefs(['convertKepub' => false, 'twoWayProgress' => true]), 'epub', 1024);
		self::assertTrue($plan['convert']);
	}

	public function testOversizeEpubFallsBackToPlainEpub(): void
	{
		$limit = (int)KoboService::DEFAULT_PREFS['kepubLimitMb'] * 1024 * 1024;
		$plan = $this->service()->deliveryPlan($this->prefs(), 'epub', $limit + 1);
		self::assertFalse($plan['convert']);
		self::assertSame('over_conversion_limit', $plan['warning']);
	}

	public function testNonEpubFormatIsNotConverted(): void
	{
		$plan = $this->service()->deliveryPlan($this->prefs(), 'pdf', 1024);
		self::assertFalse($plan['convert']);
		self::assertSame('unsupported_format', $plan['warning']);
	}
}
