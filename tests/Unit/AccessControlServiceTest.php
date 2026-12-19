<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\SettingsService;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

final class AccessControlServiceTest extends TestCase {
	public function testEmptyUserDenied(): void {
		$settings = $this->createMock(SettingsService::class);
		$groups = $this->createMock(IGroupManager::class);
		$svc = new AccessControlService($settings, $groups);
		$this->assertFalse($svc->canUseApp(''));
	}

	public function testAdminGroupUserIsAppAdmin(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('admin')->willReturn(true);
		$svc = new AccessControlService($settings, $groups);
		$this->assertTrue($svc->isAppAdmin('admin'));
		$this->assertTrue($svc->canUseApp('admin'));
	}

	public function testRestrictedModeDeniesUnknownUser(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAccessMode')->willReturn('restricted');
		$settings->method('getAccessAllowedUserIds')->willReturn(['alice']);
		$settings->method('getAccessAllowedGroupIds')->willReturn([]);
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$groups->method('isInGroup')->willReturn(false);
		$svc = new AccessControlService($settings, $groups);
		$this->assertFalse($svc->canUseApp('bob'));
		$this->assertTrue($svc->canUseApp('alice'));
	}

	public function testOpenModeAllowsNormalUser(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAccessMode')->willReturn('open');
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$svc = new AccessControlService($settings, $groups);
		$this->assertTrue($svc->canUseApp('bob'));
	}
}
