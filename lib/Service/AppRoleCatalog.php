<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

/**
 * FM-01 role model, single source of truth.
 *
 * Reader is the default for anyone who passes the access door; Library
 * Manager adds request/dock review; App Admin owns server policy. The
 * assignable map is the roster contract: settings storage key, API field and
 * UI picker id all derive from it (tested by AppRoleCatalogTest), so a new
 * role cannot be added to one surface only.
 */
final class AppRoleCatalog
{
	public const READER = 'reader';
	public const LIBRARY_MANAGER = 'library_manager';
	public const APP_ADMIN = 'app_admin';

	/** @var list<string> ordered by privilege (lowest first) */
	public const ALL = [self::READER, self::LIBRARY_MANAGER, self::APP_ADMIN];

	/**
	 * Roles an admin can assign to a person. Reader is implicit (access door).
	 *
	 * @var array<string,array{settingsKey:string,settingsGetter:string,settingsSetter:string,apiField:string,pickerId:string}>
	 */
	public const ASSIGNABLE = [
		self::LIBRARY_MANAGER => [
			'settingsKey' => 'library_manager_user_ids',
			'settingsGetter' => 'getLibraryManagerUserIds',
			'settingsSetter' => 'setLibraryManagerUserIds',
			'apiField' => 'libraryManagerUserIds',
			'pickerId' => 'bkc-access-managers',
		],
		self::APP_ADMIN => [
			'settingsKey' => 'app_admin_user_ids',
			'settingsGetter' => 'getAppAdminUserIds',
			'settingsSetter' => 'setAppAdminUserIds',
			'apiField' => 'appAdminUserIds',
			'pickerId' => 'bkc-access-admins',
		],
	];

	public static function rank(string $role): int
	{
		$index = array_search($role, self::ALL, true);
		return $index === false ? -1 : $index;
	}

	public static function isValid(string $role): bool
	{
		return in_array($role, self::ALL, true);
	}

	public static function isAssignable(string $role): bool
	{
		return isset(self::ASSIGNABLE[$role]);
	}

	/** @return list<string> */
	public static function pickerIds(): array
	{
		return array_values(array_map(static fn(array $spec): string => $spec['pickerId'], self::ASSIGNABLE));
	}
}
