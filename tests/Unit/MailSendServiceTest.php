<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AuditService;
use OCA\BookCheck\Service\EmailPreflightService;
use OCA\BookCheck\Service\FileAccessService;
use OCA\BookCheck\Service\MailAccountService;
use OCA\BookCheck\Service\MailBudgetService;
use OCA\BookCheck\Service\MailSendService;
use OCA\BookCheck\Service\MailTemplateService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ResendUniqueViolation extends \OCP\DB\Exception
{
	public function getReason(): ?int
	{
		return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
	}
}

/**
 * MOMOS F2: a resend must clone the full queued payload (subject, body,
 * attachment sizing) and stay replay-safe — the previous re-insert dropped
 * `body` and `idempotency_key`, producing empty mails and unlimited re-fires.
 */
final class MailSendServiceTest extends TestCase
{
	private array $rows = [];
	private array $ones = [];
	private array $inserted = [];
	private ?\Throwable $statementError = null;

	private function service(IDBConnection $db, ?MailBudgetService $budget = null, ?AuditService $audit = null, ?MailAccountService $accounts = null): MailSendService
	{
		return new MailSendService(
			$db,
			$this->createMock(EmailPreflightService::class),
			$this->createMock(FileAccessService::class),
			$accounts ?? $this->createMock(MailAccountService::class),
			$this->createMock(MailTemplateService::class),
			$this->createMock(IMailer::class),
			$audit ?? $this->createMock(AuditService::class),
			$this->createMock(LoggerInterface::class),
			$budget ?? $this->createMock(MailBudgetService::class),
		);
	}

	private function db(): IDBConnection
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturnCallback(fn() => array_shift($this->rows) ?? false);
			$result->method('fetchOne')->willReturnCallback(fn() => array_shift($this->ones) ?? false);
			$result->method('closeCursor')->willReturn(true);

			$expr = $this->createMock(IExpressionBuilder::class);
			$expr->method('eq')->willReturn('expr');

			$func = $this->createMock(IFunctionBuilder::class);

			$qb = $this->createMock(IQueryBuilder::class);
			foreach (['select', 'from', 'where', 'andWhere', 'insert', 'set'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('values')->willReturnCallback(function (array $values) use ($qb) {
				$this->inserted[] = $values;
				return $qb;
			});
			$qb->method('expr')->willReturn($expr);
			$qb->method('func')->willReturn($func);
			$qb->method('createNamedParameter')->willReturnArgument(0);
			$qb->method('executeQuery')->willReturn($result);
			$qb->method('executeStatement')->willReturnCallback(function () {
				if ($this->statementError !== null) {
					throw $this->statementError;
				}
				return 1;
			});
			$qb->method('getLastInsertId')->willReturn(77);
			return $qb;
		});
		return $db;
	}

	/** @return array<string,mixed> */
	private function sendRow(array $over = []): array
	{
		return array_merge([
			'id' => 55, 'book_id' => 7, 'file_id' => 9, 'recipient_id' => 3, 'provider_id' => 2,
			'to_address' => 'victim@example.com', 'subject' => 'Your book: T', 'status' => 'sent',
			'attempts' => 1, 'error_code' => null, 'attachment_name' => 't.epub',
			'attachment_size' => 1234, 'created_at' => 10, 'updated_at' => 20, 'sent_at' => 30,
		], $over);
	}

	public function testResendPreservesBodySubjectAndAttachment(): void
	{
		// getSend(original), sendBody, then getSend(new row) consume rows in order.
		$this->rows = [$this->sendRow(), $this->sendRow(['id' => 77, 'status' => 'pending', 'attempts' => 0, 'sent_at' => null])];
		$this->ones = ['Rendered body text'];

		$service = $this->service($this->db());
		$out = $service->resend('u1', 55);

		self::assertCount(1, $this->inserted, 'exactly one re-insert');
		$values = $this->inserted[0];
		self::assertSame('victim@example.com', $values['to_address']);
		self::assertSame('Your book: T', $values['subject']);
		self::assertSame('Rendered body text', $values['body'], 'the rendered body must be cloned, not dropped');
		self::assertSame(1234, $values['attachment_size']);
		self::assertSame('resend:55', $values['idempotency_key']);
		self::assertSame('pending', $values['status']);
		self::assertSame(0, $values['attempts']);
		self::assertSame(77, $out['id']);
	}

	public function testResendIsIdempotentUnderReplay(): void
	{
		// Each resend() call: getSend(original) → sendBody → insert throws →
		// findByKey. Two replays = two full cycles through the queues.
		$existing = $this->sendRow(['id' => 77, 'status' => 'pending']);
		$this->rows = [$this->sendRow(), $existing, $this->sendRow(), $existing];
		$this->ones = ['Rendered body text', 'Rendered body text'];
		$this->statementError = new ResendUniqueViolation('duplicate key');

		$audit = $this->createMock(AuditService::class);
		// A replayed resend returns the existing row — no second mail, no audit write.
		$audit->expects(self::never())->method('log');

		$service = $this->service($this->db(), null, $audit);
		$out = $service->resend('u1', 55);
		$out = $service->resend('u1', 55);

		self::assertSame(77, $out['id']);
	}

	public function testResendRefusesWhileOriginalIsPending(): void
	{
		$this->rows = [$this->sendRow(['status' => 'pending'])];
		$this->expectException(ValidationException::class);
		$this->service($this->db())->resend('u1', 55);
	}
}
