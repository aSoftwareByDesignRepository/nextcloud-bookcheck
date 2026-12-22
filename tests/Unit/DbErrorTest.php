<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\DbError;
use OCP\DB\Exception as DbException;
use PHPUnit\Framework\TestCase;

/** NC32+ wraps driver errors, so unique violations must be matched by reason. */
final class DbErrorTest extends TestCase
{
	public function testUniqueReasonIsRecognized(): void
	{
		$e = new class('dup', 0, null) extends DbException {
			public function getReason(): ?int
			{
				return DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
		self::assertTrue(DbError::isUniqueConstraint($e));
	}

	public function testGenericConstraintIsAlsoAccepted(): void
	{
		$e = new class('fk', 0, null) extends DbException {
			public function getReason(): ?int
			{
				return DbException::REASON_CONSTRAINT_VIOLATION;
			}
		};
		self::assertTrue(DbError::isUniqueConstraint($e));
	}

	public function testOtherReasonsAndForeignThrowablesAreRejected(): void
	{
		$other = new class('deadlock', 0, null) extends DbException {
			public function getReason(): ?int
			{
				return DbException::REASON_DEADLOCK;
			}
		};
		self::assertFalse(DbError::isUniqueConstraint($other));
		self::assertFalse(DbError::isUniqueConstraint(new \RuntimeException('nope')));
	}
}
