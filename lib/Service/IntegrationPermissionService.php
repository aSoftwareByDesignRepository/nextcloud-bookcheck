<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\ValidationException;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * FM-12/13/14: per-user integration permissions (`kobo_sync`,
 * `koreader_sync`, `hardcover_sync`).
 *
 * Default on for anyone who passes the access door; an app admin can
 * restrict one person. The server route is the gate and the settings UI only
 * renders the surface when allowed (asserted, never CSS-hidden).
 */
class IntegrationPermissionService
{
	public const KOBO = 'kobo_sync';
	public const KOREADER = 'koreader_sync';
	public const HARDCOVER = 'hardcover_sync';
	public const AI_BUILD = 'build_story_guides';

	/** @var list<string> */
	public const ALL = [self::KOBO, self::KOREADER, self::HARDCOVER, self::AI_BUILD];

	public function __construct(
		private IConfig $config,
		private AccessControlService $access,
		private IUserManager $users,
		private AuditService $audit,
	) {
	}

	public function isAllowed(string $userId, string $permission): bool
	{
		if (!in_array($permission, self::ALL, true)) {
			return false;
		}
		if ($userId === '' || !$this->access->canUseApp($userId)) {
			return false;
		}
		return $this->config->getUserValue($userId, 'bookcheck', $permission, '1') === '1';
	}

	public function setForUser(string $adminId, string $targetUserId, string $permission, bool $allowed): bool
	{
		if (!$this->access->isAppAdmin($adminId)) {
			throw new ForbiddenException('BookCheck app admin access is required.');
		}
		if (!in_array($permission, self::ALL, true)) {
			throw new ValidationException('Unknown permission.', ['permission' => 'invalid']);
		}
		if ($this->users->get($targetUserId) === null) {
			throw new ValidationException('That user was not found.', ['userId' => 'invalid']);
		}
		$this->config->setUserValue($targetUserId, 'bookcheck', $permission, $allowed ? '1' : '0');
		$this->audit->log($adminId, 'integration.permission_changed', 'user', $targetUserId, [
			'permission' => $permission,
			'allowed' => $allowed,
		]);
		return $allowed;
	}

	/** @return array<string,bool> */
	public function allFor(string $userId): array
	{
		$out = [];
		foreach (self::ALL as $permission) {
			$out[$permission] = $this->isAllowed($userId, $permission);
		}
		return $out;
	}
}
