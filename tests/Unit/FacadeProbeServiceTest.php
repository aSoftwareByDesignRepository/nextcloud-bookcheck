<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\FacadeProbeService;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FacadeProbeServiceTest extends TestCase
{
	public function testStandaloneReturnsFalseForSiblings(): void
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$logger = $this->createMock(LoggerInterface::class);
		$probe = new FacadeProbeService($apps, $logger);

		self::assertFalse($probe->learncheckAvailable());
		self::assertFalse($probe->audiocheckAvailable());
		self::assertFalse($probe->vaultcheckAvailable());
		$matrix = $probe->capabilityMatrix();
		self::assertArrayHasKey('learncheck', $matrix);
		self::assertArrayHasKey('audiocheck', $matrix);
		self::assertArrayHasKey('vaultcheck', $matrix);
		self::assertFalse($matrix['learncheck']);
	}

	public function testAttentionFromSiblingsEmptyWhenNoneInstalled(): void
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$logger = $this->createMock(LoggerInterface::class);
		$probe = new FacadeProbeService($apps, $logger);
		$res = $probe->attentionFromSiblings('alice');
		self::assertSame([], $res['chips']);
	}
}
