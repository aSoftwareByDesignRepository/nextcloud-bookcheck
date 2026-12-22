<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

use OCP\DB\Exception as DbException;

/**
 * Nextcloud 32+ wraps driver errors in OCP\DB\Exception (DbalException), so a
 * `catch (Doctrine\...\UniqueConstraintViolationException)` never fires at
 * runtime. Branch on the portable reason instead.
 */
final class DbError
{
	public static function isUniqueConstraint(\Throwable $e): bool
	{
		if (!$e instanceof DbException) {
			return false;
		}
		return in_array($e->getReason(), [
			DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION,
			DbException::REASON_CONSTRAINT_VIOLATION,
		], true);
	}
}
