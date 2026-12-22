<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\ValidationException;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * FM-15: `email_send` permission. Default on for every user who passes the
 * access door; an app admin can restrict one person. The API is the gate and
 * the UI renders the send surface only when allowed (asserted, not CSS-hidden).
 */
class MailPermissionService
{
	public const PREF = 'email_send';

	public function __construct(
		private IConfig $config,
		private AccessControlService $access,
		private IUserManager $users,
		private AuditService $audit,
	) {
	}

	public function canSend(string $userId): bool
	{
		if ($userId === '' || !$this->access->canUseApp($userId)) {
			return false;
		}
		return $this->config->getUserValue($userId, 'bookcheck', self::PREF, '1') === '1';
	}

	public function setForUser(string $adminId, string $targetUserId, bool $allowed): bool
	{
		if (!$this->access->isAppAdmin($adminId)) {
			throw new ForbiddenException('BookCheck app admin access is required.');
		}
		if ($this->users->get($targetUserId) === null) {
			throw new ValidationException('That user was not found.', ['userId' => 'invalid']);
		}
		$this->config->setUserValue($targetUserId, 'bookcheck', self::PREF, $allowed ? '1' : '0');
		$this->audit->log($adminId, 'email.permission_changed', 'user', $targetUserId, ['allowed' => $allowed]);
		return $allowed;
	}
}
