<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\AudioCheckBridgeService;
use OCA\BookCheck\Service\FacadeProbeService;
use PHPUnit\Framework\TestCase;

final class AudioCheckBridgeServiceTest extends TestCase
{
	public function testDurationMismatchAboveFivePercent(): void
	{
		self::assertTrue(AudioCheckBridgeService::durationMismatch(100.0, 106.0));
		self::assertFalse(AudioCheckBridgeService::durationMismatch(100.0, 104.0));
		self::assertFalse(AudioCheckBridgeService::durationMismatch(0.0, 10.0));
	}

	public function testListeningPercent(): void
	{
		self::assertSame(50.0, AudioCheckBridgeService::listeningPercent(['durationSeconds' => 100, 'positionSeconds' => 50]));
		self::assertNull(AudioCheckBridgeService::listeningPercent(['durationSeconds' => 0, 'positionSeconds' => 50]));
		self::assertNull(AudioCheckBridgeService::listeningPercent(null));
	}

	public function testAudiobookProgressNullWhenUnavailable(): void
	{
		$probe = $this->createMock(FacadeProbeService::class);
		$probe->method('audiocheckAvailable')->willReturn(false);
		$bridge = new AudioCheckBridgeService($probe, $this->createMock(\Psr\Log\LoggerInterface::class));
		self::assertNull($bridge->audiobookProgress('alice', 'bkc1.x.y'));
		self::assertFalse($bridge->isAvailable());
	}
}
