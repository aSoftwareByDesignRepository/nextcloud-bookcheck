<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\AppRoleCatalog;
use OCA\BookCheck\Service\SettingsService;
use PHPUnit\Framework\TestCase;

/**
 * FM-01 / AC-01-6: the role roster is one source. Server validation, settings
 * storage and the rendered UI must all derive from AppRoleCatalog - a role
 * cannot exist on one surface only.
 */
final class AppRoleCatalogTest extends TestCase
{
	public function testRoleRosterIsExactAndOrderedByPrivilege(): void
	{
		self::assertSame(['reader', 'library_manager', 'app_admin'], AppRoleCatalog::ALL);
		self::assertSame(['library_manager', 'app_admin'], array_keys(AppRoleCatalog::ASSIGNABLE));
		self::assertGreaterThan(AppRoleCatalog::rank(AppRoleCatalog::READER), AppRoleCatalog::rank(AppRoleCatalog::LIBRARY_MANAGER));
		self::assertGreaterThan(AppRoleCatalog::rank(AppRoleCatalog::LIBRARY_MANAGER), AppRoleCatalog::rank(AppRoleCatalog::APP_ADMIN));
		self::assertSame(-1, AppRoleCatalog::rank('owner'), 'collection roles are a different catalog');
		self::assertFalse(AppRoleCatalog::isValid('owner'));
	}

	public function testEveryNonReaderRoleIsAssignable(): void
	{
		foreach (AppRoleCatalog::ALL as $role) {
			if ($role === AppRoleCatalog::READER) {
				self::assertFalse(AppRoleCatalog::isAssignable($role), 'reader comes from the access door');
				continue;
			}
			self::assertTrue(AppRoleCatalog::isAssignable($role), $role . ' must be assignable');
		}
	}

	public function testEveryAssignableRoleHasStorageApiAndUi(): void
	{
		$app = __DIR__ . '/../..';
		$template = (string)file_get_contents($app . '/templates/pages/settings.php');
		$js = (string)file_get_contents($app . '/js/pages/settings.js');
		$controller = (string)file_get_contents($app . '/lib/Controller/ApiController.php');
		$settings = (string)file_get_contents($app . '/lib/Service/SettingsService.php');
		foreach (AppRoleCatalog::ASSIGNABLE as $role => $spec) {
			self::assertTrue(method_exists(SettingsService::class, $spec['settingsGetter']), $role . ' getter');
			self::assertTrue(method_exists(SettingsService::class, $spec['settingsSetter']), $role . ' setter');
			self::assertStringContainsString($spec['settingsKey'], $settings, $role . ' storage key');
			// The controller iterates the catalog instead of hardcoding a field.
			self::assertStringContainsString('AppRoleCatalog::ASSIGNABLE', $controller, $role . ' server roster');
			self::assertStringContainsString($spec['apiField'], $js, $role . ' JS field');
			self::assertStringContainsString($spec['pickerId'], $template, $role . ' template picker');
			self::assertStringContainsString($spec['pickerId'], $js, $role . ' JS picker');
		}
		self::assertSame(['bkc-access-managers', 'bkc-access-admins'], AppRoleCatalog::pickerIds());
	}
}
