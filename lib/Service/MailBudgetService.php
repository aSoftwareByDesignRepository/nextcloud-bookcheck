<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Durable outbound-mail budget (api-security-patterns §10).
 *
 * The HTTP throttle on the mail routes counts *calls* — one sendToGroup call
 * can mint N outbound mails, so a call-count cap is not a bound. The bound
 * must live on dimensions the attacker cannot rotate: mails per user per day
 * and mails per recipient address per day, counted against the durable
 * bkc_mail_sends ledger (rows are never deleted — history is a feature).
 *
 * Counted at queue time, before the row exists: over-budget sends are refused
 * before they can consume a single SMTP attempt. sendToGroup inherits the
 * check per recipient (over-budget members are skipped, not aborted).
 */
class MailBudgetService
{
	/** Rolling-24h cap per instance user — generous for "send to my kindles". */
	public const PER_USER_DAILY_CAP = 100;
	/** Rolling-24h cap per destination address — bounds victim-directed spam. */
	public const PER_RECIPIENT_DAILY_CAP = 20;
	public const WINDOW_SECONDS = 86_400;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Refuse a queue-write when either durable budget is exhausted.
	 *
	 * @throws ValidationException always — callers may catch and skip.
	 */
	public function assertAllowed(string $userId, string $toEmail): void
	{
		$since = time() - self::WINDOW_SECONDS;
		if ($this->userCount($userId, $since) >= self::PER_USER_DAILY_CAP) {
			throw new ValidationException(
				'Daily email limit reached — try again tomorrow.',
				['mail' => 'user_cap'],
			);
		}
		if ($this->recipientCount($toEmail, $since) >= self::PER_RECIPIENT_DAILY_CAP) {
			throw new ValidationException(
				'Too many messages to this address — try again tomorrow.',
				['mail' => 'recipient_cap'],
			);
		}
	}

	/** Queued+sent+failed sends by this user in the window — every row consumed budget. */
	public function userCount(string $userId, int $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** Sends to one address across ALL users in the window — the victim dimension. */
	public function recipientCount(string $toEmail, int $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from(Schema::MAIL_SENDS)
			// LOWER() on the column: recipients written before case-normalisation
			// stay counted — a case-variant must not slip the cap.
			->where($qb->expr()->eq($qb->func()->lower('to_address'), $qb->createNamedParameter(strtolower($toEmail))))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
