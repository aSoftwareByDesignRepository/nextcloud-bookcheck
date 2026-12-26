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
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-15 / MOMOS F1 / Zeus FM-01: the durable outbound-mail budget is the only
 * bound that survives caller-side throttling AND concurrent queue writes —
 * it counts mails including the just-inserted 'verifying' row, never calls.
 */
final class MailOutboundBudgetTest extends TestCase
{
	private array $fetchOnes = [];
	private array $lowerCalls = [];

	private function db(): IDBConnection&MockObject
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$result = $this->createMock(IResult::class);
			$result->method('fetchOne')->willReturnCallback(fn() => array_shift($this->fetchOnes) ?? false);
			$result->method('closeCursor')->willReturn(true);

			$expr = $this->createMock(IExpressionBuilder::class);
			$expr->method('eq')->willReturn('expr');
			$expr->method('gte')->willReturn('expr');

			$func = $this->createMock(IFunctionBuilder::class);
			$func->method('count')->willReturn($this->createMock(IQueryFunction::class));
			$func->method('lower')->willReturnCallback(function (string $col): IQueryFunction {
				$this->lowerCalls[] = $col;
				return $this->createMock(IQueryFunction::class);
			});

			$qb = $this->createMock(IQueryBuilder::class);
			foreach (['select', 'from', 'where', 'andWhere'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('expr')->willReturn($expr);
			$qb->method('func')->willReturn($func);
			$qb->method('createNamedParameter')->willReturnArgument(0);
			$qb->method('executeQuery')->willReturn($result);
			return $qb;
		});
		return $db;
	}

	public function testDailyUserMailCapEnforced(): void
	{
		// verifyQueued counts the caller's own just-inserted row: cap+1 breaches.
		$this->fetchOnes = [MailBudgetService::PER_USER_DAILY_CAP + 1];
		$db = $this->db();
		$db->expects(self::once())->method('getQueryBuilder');
		$this->expectException(ValidationException::class);
		(new MailBudgetService($db))->verifyQueued('u1', 'victim@example.com');
	}

	public function testPerRecipientCapEnforced(): void
	{
		$this->fetchOnes = [3, MailBudgetService::PER_RECIPIENT_DAILY_CAP + 1];
		$this->expectException(ValidationException::class);
		(new MailBudgetService($this->db()))->verifyQueued('u1', 'victim@example.com');
	}

	public function testRecipientCapComparesCaseInsensitive(): void
	{
		$this->fetchOnes = [0, 0];
		(new MailBudgetService($this->db()))->verifyQueued('u1', 'Victim@Example.COM');
		self::assertSame(['to_address'], $this->lowerCalls, 'recipient count must fold case on the column');
	}

	public function testAllowsWhenBothBudgetsHaveRoom(): void
	{
		// Inclusive boundary: the caller's own row is already counted, so
		// exactly-at-cap still passes — the NEXT mail is the one refused.
		$this->fetchOnes = [MailBudgetService::PER_USER_DAILY_CAP, MailBudgetService::PER_RECIPIENT_DAILY_CAP];
		(new MailBudgetService($this->db()))->verifyQueued('u1', 'victim@example.com');
		self::assertCount(0, $this->fetchOnes);
	}

	/**
	 * The finding: #[Throttle] counts HTTP calls while one sendToGroup call
	 * mints N mails. The budget must bound the fan-out itself — over-budget
	 * members are skipped, not silently mailed.
	 */
	public function testFanoutBoundedWhenApiThrottlePasses(): void
	{
		$memberCount = MailAccountService::MAX_GROUP_MEMBERS;
		$members = [];
		for ($i = 1; $i <= $memberCount; $i++) {
			$members[] = ['id' => $i, 'email' => "v{$i}@example.com", 'deviceType' => 'generic', 'preferredFormat' => null, 'templateId' => null];
		}

		$accounts = $this->createMock(MailAccountService::class);
		$accounts->method('groupRecipients')->willReturn($members);
		$accounts->method('getRecipient')->willReturnCallback(static fn(string $u, int $id): array => $members[$id - 1]);
		$accounts->method('defaultProvider')->willReturn(['id' => 2, 'fromAddress' => 'me@inst.example', 'fromName' => 'Me']);
		$accounts->method('getPreferences')->willReturn(['defaultRecipientId' => null, 'defaultTemplateId' => null]);

		$preflight = $this->createMock(EmailPreflightService::class);
		$preflight->method('resolve')->willReturn(['ok' => true, 'fileId' => 9, 'size' => 10, 'format' => 'epub', 'subject' => 's']);

		$templates = $this->createMock(MailTemplateService::class);
		$templates->method('resolve')->willReturn(['subject' => '{title}', 'body' => '{author}']);

		// Budget admits exactly 3 mails, then refuses — the fan-out must stop there.
		$budgetCalls = 0;
		$budget = $this->createMock(MailBudgetService::class);
		$budget->method('verifyQueued')->willReturnCallback(static function () use (&$budgetCalls): void {
			if (++$budgetCalls > 3) {
				throw new ValidationException('Daily email limit reached — try again tomorrow.', ['mail' => 'user_cap']);
			}
		});

		$sendRow = [
			'id' => 1, 'book_id' => 7, 'file_id' => 9, 'recipient_id' => 1, 'provider_id' => 2,
			'to_address' => 'v1@example.com', 'subject' => 's', 'status' => 'pending', 'attempts' => 0,
			'error_code' => null, 'attachment_name' => null, 'attachment_size' => 10,
			'created_at' => 1, 'updated_at' => 1, 'sent_at' => null,
			'title' => 'T', 'authors_json' => '[]', 'format' => 'epub', 'series' => null,
			'series_index' => null, 'publisher' => null, 'published_at' => null, 'language' => null,
			'identifiers_json' => '[]', 'page_count' => null,
		];

		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn($sendRow);
		$result->method('closeCursor')->willReturn(true);

		$expr = $this->createMock(IExpressionBuilder::class);
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'leftJoin', 'where', 'andWhere', 'insert', 'update', 'delete', 'set'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('values')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('executeStatement')->willReturn(1);
		$qb->method('getLastInsertId')->willReturn(1);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$service = new MailSendService(
			$db,
			$preflight,
			$this->createMock(FileAccessService::class),
			$accounts,
			$templates,
			$this->createMock(IMailer::class),
			$this->createMock(AuditService::class),
			$this->createMock(LoggerInterface::class),
			$budget,
		);

		$out = $service->sendToGroup('u1', 7, 42);
		self::assertCount(3, $out['sends']);
		self::assertSame($memberCount - 3, $out['skipped']);
		self::assertSame($memberCount, $budgetCalls, 'every member asked the budget — none bypassed it');
	}
}
