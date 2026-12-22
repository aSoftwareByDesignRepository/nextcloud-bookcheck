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
		$this->assertSame('none', $svc->effectiveRole(''));
	}

	public function testAdminGroupUserIsAppAdmin(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('admin')->willReturn(true);
		$svc = new AccessControlService($settings, $groups);
		$this->assertTrue($svc->isAppAdmin('admin'));
		$this->assertTrue($svc->canUseApp('admin'));
		$this->assertSame('app_admin', $svc->effectiveRole('admin'));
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
		$this->assertSame('reader', $svc->effectiveRole('alice'));
		$this->assertFalse($svc->canManageLibrary('alice'));
	}

	public function testOpenModeAllowsNormalUser(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAccessMode')->willReturn('open');
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$svc = new AccessControlService($settings, $groups);
		$this->assertTrue($svc->canUseApp('bob'));
		$this->assertSame('reader', $svc->effectiveRole('bob'));
	}

	public function testRoleRankingInsideTheDoor(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAccessMode')->willReturn('open');
		$settings->method('getAppAdminUserIds')->willReturn(['owner']);
		$settings->method('getLibraryManagerUserIds')->willReturn(['mgr', 'owner']);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$svc = new AccessControlService($settings, $groups);
		$this->assertSame('library_manager', $svc->effectiveRole('mgr'));
		$this->assertTrue($svc->canManageLibrary('mgr'));
		$this->assertSame('app_admin', $svc->effectiveRole('owner'), 'app admin outranks manager');
		$this->assertSame('reader', $svc->effectiveRole('someone'));
		$this->assertFalse($svc->canManageLibrary('someone'));
	}

	public function testAccessDoorIsTheOuterGateEvenForManagers(): void {
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAccessMode')->willReturn('restricted');
		$settings->method('getAccessAllowedUserIds')->willReturn([]);
		$settings->method('getAccessAllowedGroupIds')->willReturn([]);
		$settings->method('getAppAdminUserIds')->willReturn([]);
		$settings->method('getLibraryManagerUserIds')->willReturn(['mgr']);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(false);
		$groups->method('isInGroup')->willReturn(false);
		$svc = new AccessControlService($settings, $groups);
		$this->assertFalse($svc->canUseApp('mgr'));
		$this->assertSame('none', $svc->effectiveRole('mgr'), 'no role when the door rejects');
		$this->assertFalse($svc->canManageLibrary('mgr'));

		$settings2 = $this->createMock(SettingsService::class);
		$settings2->method('getAccessMode')->willReturn('restricted');
		$settings2->method('getAccessAllowedUserIds')->willReturn(['mgr']);
		$settings2->method('getAccessAllowedGroupIds')->willReturn([]);
		$settings2->method('getAppAdminUserIds')->willReturn([]);
		$settings2->method('getLibraryManagerUserIds')->willReturn(['mgr']);
		$svc2 = new AccessControlService($settings2, $groups);
		$this->assertSame('library_manager', $svc2->effectiveRole('mgr'));
	}
}
