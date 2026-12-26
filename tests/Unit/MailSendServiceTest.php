<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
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
 * MOMOS F2 + Zeus FM-01: a resend must clone the full queued payload (subject,
 * body, attachment sizing), stay replay-safe, and — like send() — queue as
 * 'verifying', prove the durable budget including its own row, then flip to
 * 'pending'. A breached verify deletes the row: unverifiable mail never
 * reaches the drain.
 */
final class MailSendServiceTest extends TestCase
{
	private array $rows = [];
	private array $ones = [];
	private array $inserted = [];
	private array $updates = [];
	private array $deletes = [];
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
			foreach (['select', 'from', 'leftJoin', 'where', 'andWhere', 'orderBy', 'setMaxResults', 'insert', 'set'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('update')->willReturnCallback(function (string $table) use ($qb): IQueryBuilder {
				$this->updates[] = $table;
				return $qb;
			});
			$qb->method('delete')->willReturnCallback(function (string $table) use ($qb): IQueryBuilder {
				$this->deletes[] = $table;
				return $qb;
			});
			$qb->method('values')->willReturnCallback(function (array $values) use ($qb): IQueryBuilder {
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
		self::assertSame('verifying', $values['status'], 'rows queue as verifying — never pending until budgeted');
		self::assertSame(0, $values['attempts']);
		self::assertSame([Schema::MAIL_SENDS], $this->updates, 'verified row must be flipped to pending');
		self::assertSame([], $this->deletes);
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
		self::assertSame([], $this->updates, 'a replay never reaches the verify/flip stage');
	}

	public function testResendRejectsAndRemovesRowWhenBudgetBreached(): void
	{
		$this->rows = [$this->sendRow()];
		$this->ones = ['Rendered body text'];

		$budget = $this->createMock(MailBudgetService::class);
		$budget->method('verifyQueued')->willThrowException(
			new ValidationException('Daily email limit reached — try again tomorrow.', ['mail' => 'user_cap'])
		);

		$service = $this->service($this->db(), $budget);

		try {
			$service->resend('u1', 55);
			self::fail('over-budget resend must throw');
		} catch (ValidationException) {
			// expected
		}
		self::assertSame('verifying', $this->inserted[0]['status'] ?? null);
		self::assertSame([Schema::MAIL_SENDS], $this->deletes, 'breached verify must delete its own row');
		self::assertSame([], $this->updates, 'a breached row is never flipped to pending');
	}

	public function testSendRejectsAndRemovesRowWhenBudgetBreached(): void
	{
		$accounts = $this->createMock(MailAccountService::class);
		$accounts->method('getRecipient')->willReturn(['id' => 3, 'email' => 'victim@example.com', 'deviceType' => 'generic', 'preferredFormat' => null, 'templateId' => null]);
		$accounts->method('defaultProvider')->willReturn(['id' => 2, 'fromAddress' => 'me@inst.example', 'fromName' => 'Me']);
		$accounts->method('getPreferences')->willReturn(['defaultRecipientId' => null, 'defaultTemplateId' => null]);

		$preflight = $this->createMock(EmailPreflightService::class);
		$preflight->method('resolve')->willReturn(['ok' => true, 'fileId' => 9, 'size' => 10, 'format' => 'epub', 'subject' => 's']);

		// preflightBook consumes one fetch — a minimal book row.
		$this->rows = [['id' => 7, 'title' => 'T', 'authors_json' => '[]', 'format' => 'epub', 'series' => null, 'series_index' => null, 'publisher' => null, 'published_at' => null, 'language' => null, 'identifiers_json' => '[]', 'page_count' => null]];

		$templates = $this->createMock(MailTemplateService::class);
		$templates->method('resolve')->willReturn(['subject' => '{title}', 'body' => '{author}']);

		$budget = $this->createMock(MailBudgetService::class);
		$budget->method('verifyQueued')->willThrowException(
			new ValidationException('Daily email limit reached — try again tomorrow.', ['mail' => 'user_cap'])
		);

		$service = new MailSendService(
			$this->db(),
			$preflight,
			$this->createMock(FileAccessService::class),
			$accounts,
			$templates,
			$this->createMock(IMailer::class),
			$this->createMock(AuditService::class),
			$this->createMock(LoggerInterface::class),
			$budget,
		);

		try {
			$service->send('u1', 7, 3);
			self::fail('over-budget send must throw');
		} catch (ValidationException) {
			// expected
		}
		self::assertSame('verifying', $this->inserted[0]['status'] ?? null);
		self::assertSame([Schema::MAIL_SENDS], $this->deletes);
		self::assertSame([], $this->updates);
	}

	public function testResendRefusesWhileOriginalIsPending(): void
	{
		$this->rows = [$this->sendRow(['status' => 'pending'])];
		$this->expectException(ValidationException::class);
		$this->service($this->db())->resend('u1', 55);
	}
}
