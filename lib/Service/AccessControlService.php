<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\IGroupManager;

/**
 * FM-01 access door + role resolution. The access door decides whether a
 * user may enter at all; the role decides what they may do inside.
 *
 * Nextcloud admins and configured app admins always pass the door. Library
 * managers do not bypass it: the door stays authoritative for everyone but
 * admins, and the manager role only adds capabilities once inside.
 */
class AccessControlService {
	public function __construct(
		private readonly SettingsService $settings,
		private readonly IGroupManager $groupManager,
	) {
	}

	public function canUseApp(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($this->isAppAdmin($uid)) {
			return true;
		}
		if ($this->settings->getAccessMode() === 'open') {
			return true;
		}
		if (in_array($uid, $this->settings->getAccessAllowedUserIds(), true)) {
			return true;
		}
		foreach ($this->settings->getAccessAllowedGroupIds() as $gid) {
			if ($gid !== '' && $this->groupManager->isInGroup($uid, $gid)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Highest role for a user: app_admin > library_manager > reader > none.
	 * The door is the outer gate, so a user it rejects has no role.
	 */
	public function effectiveRole(string $uid): string {
		if (!$this->canUseApp($uid)) {
			return 'none';
		}
		if ($this->isAppAdmin($uid)) {
			return AppRoleCatalog::APP_ADMIN;
		}
		if ($this->isLibraryManager($uid)) {
			return AppRoleCatalog::LIBRARY_MANAGER;
		}
		return AppRoleCatalog::READER;
	}

	public function canManageLibrary(string $uid): bool {
		return AppRoleCatalog::rank($this->effectiveRole($uid)) >= AppRoleCatalog::rank(AppRoleCatalog::LIBRARY_MANAGER);
	}

	public function isAppAdmin(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($this->groupManager->isAdmin($uid)) {
			return true;
		}
		return in_array($uid, $this->settings->getAppAdminUserIds(), true);
	}

	public function isLibraryManager(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		return in_array($uid, $this->settings->getLibraryManagerUserIds(), true);
	}
}
