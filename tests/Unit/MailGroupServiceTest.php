<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\MailAccountService;
use OCA\BookCheck\Service\SecretCipher;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use PHPUnit\Framework\TestCase;

/**
 * MOMOS F1: group membership must be hard-capped — one sendToGroup call
 * mints count(members) outbound mails, so an uncapped group is an uncapped
 * fan-out even when per-call HTTP throttles hold.
 */
final class MailGroupServiceTest extends TestCase
{
	private array $rows = [];
	private array $alls = [];

	private function service(IDBConnection $db): MailAccountService
	{
		return new MailAccountService(
			$db,
			$this->createMock(SecretCipher::class),
			$this->createMock(IMailer::class),
			$this->createMock(AuditService::class),
		);
	}

	private function db(): IDBConnection&\PHPUnit\Framework\MockObject\MockObject
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturnCallback(fn() => array_shift($this->rows) ?? ['id' => 9, 'name' => 'g', 'created_at' => 1, 'updated_at' => 1]);
			$result->method('fetchAll')->willReturnCallback(fn() => array_shift($this->alls) ?? []);
			$result->method('closeCursor')->willReturn(true);

			$expr = $this->createMock(IExpressionBuilder::class);
			$expr->method('eq')->willReturn('expr');

			$func = $this->createMock(IFunctionBuilder::class);
			$func->method('count')->willReturn($this->createMock(IQueryFunction::class));

			$qb = $this->createMock(IQueryBuilder::class);
			foreach (['select', 'from', 'where', 'andWhere', 'insert', 'update', 'delete', 'set'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('values')->willReturnSelf();
			$qb->method('expr')->willReturn($expr);
			$qb->method('func')->willReturn($func);
			$qb->method('createNamedParameter')->willReturnArgument(0);
			$qb->method('executeQuery')->willReturn($result);
			$qb->method('executeStatement')->willReturn(1);
			$qb->method('getLastInsertId')->willReturn(9);
			return $qb;
		});
		return $db;
	}

	public function testCreateGroupRejectsMembershipOverLimit(): void
	{
		$db = $this->createMock(IDBConnection::class);
		// Rejected before a single query or transaction — no partial writes.
		$db->expects(self::never())->method('getQueryBuilder');
		$db->expects(self::never())->method('beginTransaction');

		$this->expectException(ValidationException::class);
		$this->service($db)->createGroup('u1', 'kindles', range(1, MailAccountService::MAX_GROUP_MEMBERS + 1));
	}

	public function testUpdateGroupRejectsMembershipOverLimit(): void
	{
		$db = $this->db();
		// groupRow() reads once, then the member cap must refuse before the tx.
		$this->rows = [['id' => 5, 'name' => 'g', 'created_at' => 1, 'updated_at' => 1]];
		$db->expects(self::never())->method('beginTransaction');

		$this->expectException(ValidationException::class);
		$this->service($db)->updateGroup('u1', 5, ['recipientIds' => range(1, MailAccountService::MAX_GROUP_MEMBERS + 1)]);
	}

	public function testCreateGroupAllowsExactlyMaxMembers(): void
	{
		$db = $this->db();
		// normalizeGroup reads back the member ids.
		$this->alls = [array_map(static fn(int $i): array => ['recipient_id' => $i], range(1, MailAccountService::MAX_GROUP_MEMBERS))];

		$group = $this->service($db)->createGroup('u1', 'kindles', range(1, MailAccountService::MAX_GROUP_MEMBERS));
		self::assertCount(MailAccountService::MAX_GROUP_MEMBERS, $group['recipientIds']);
	}
}
