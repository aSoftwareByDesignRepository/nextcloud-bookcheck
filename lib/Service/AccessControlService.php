<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\IGroupManager;

/**
 * FM-01 access door. Default is open (matches spec: access door exists, mode Open/Restricted).
 * Admin-group members and explicitly configured app admins are always allowed.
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

	public function isAppAdmin(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($this->groupManager->isAdmin($uid)) {
			return true;
		}
		return in_array($uid, $this->settings->getAppAdminUserIds(), true);
	}
}
