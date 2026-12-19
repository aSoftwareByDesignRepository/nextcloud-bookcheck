<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Repair\UninstallRepairFlow;
use PHPUnit\Framework\TestCase;

/**
 * FM-25 / AC-25-2: app removal is destructive, a disable never is.
 */
final class UninstallRepairFlowTest extends TestCase
{
	public function testRemovalContexts(): void
	{
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\Installer', 'function' => 'removeApp'],
		]));
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\Core\\Command\\App\\Remove', 'function' => 'execute'],
		]));
		self::assertTrue(UninstallRepairFlow::isRemovalContext([
			['class' => 'OCA\\Settings\\Controller\\AppSettingsController', 'function' => 'uninstallApp'],
		]));
	}

	public function testDisableContextIsNotRemoval(): void
	{
		self::assertFalse(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\App\\AppManager', 'function' => 'disableApp'],
			['class' => 'OC\\Core\\Command\\App\\Disable', 'function' => 'execute'],
		]));
	}

	public function testEmptyOrUnrelatedBacktraceIsNotRemoval(): void
	{
		self::assertFalse(UninstallRepairFlow::isRemovalContext([]));
		self::assertFalse(UninstallRepairFlow::isRemovalContext([
			['class' => 'OC\\Migration\\Repair', 'function' => 'run'],
		]));
	}

	public function testRealBacktraceInThisTestIsNotRemoval(): void
	{
		self::assertFalse(UninstallRepairFlow::isRemovalContext());
	}
}
