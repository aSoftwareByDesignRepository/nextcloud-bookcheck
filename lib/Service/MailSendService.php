<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\MailRetryPolicy;
use OCA\BookCheck\Util\MailTemplateRenderer;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * FM-15: queue and deliver book files by email.
 *
 * Sending is a background job with a per-row CAS claim (a retried worker can
 * never send twice), bounded retries and a history of every attempt. Real
 * delivery goes through the Nextcloud mailer; in this workspace that is the
 * MailHog SMTP sink, so the pipeline is provable without a real provider.
 */
class MailSendService
{
	public const MAX_ATTACHMENT_BYTES = 50 * 1024 * 1024;
	public const STALE_WORKING_SECONDS = 600;
	/** Rows stuck 'verifying' longer than this crashed between insert and budget check. */
	public const STALE_VERIFYING_SECONDS = 300;

	public function __construct(
		private IDBConnection $db,
		private EmailPreflightService $preflight,
		private FileAccessService $files,
		private MailAccountService $accounts,
		private MailTemplateService $templates,
		private IMailer $mailer,
		private AuditService $audit,
		private LoggerInterface $logger,
		private MailBudgetService $budget,
	) {
	}

	/**
	 * Resolve and queue one send. No mail leaves this method.
	 *
	 * @return array<string,mixed>
	 */
	public function send(string $userId, int $bookId, int $recipientId, ?string $overrideFormat = null, ?string $idempotencyKey = null, ?int $templateId = null): array
	{
		$recipient = $this->accounts->getRecipient($userId, $recipientId);
		$provider = $this->accounts->defaultProvider($userId);
		if ($provider === null) {
			throw new ValidationException('Set up a mail identity before sending.', ['provider' => 'missing']);
		}
		$key = $idempotencyKey !== null ? mb_substr(preg_replace('/[^A-Za-z0-9._:-]/', '', $idempotencyKey) ?? '', 0, 64) : null;
		if ($key !== null && $key !== '') {
			$existing = $this->findByKey($userId, $key);
			if ($existing !== null) {
				return $this->normalizeSend($existing);
			}
		}
		$resolved = $this->preflight->resolve(
			$userId,
			$bookId,
			(string)$recipient['deviceType'],
			$overrideFormat,
			$recipient['preferredFormat'],
			'Your book',
		);
		if (!$resolved['ok']) {
			throw new ValidationException('This book cannot be sent to that recipient.', ['format' => (string)$resolved['reason']]);
		}
		$book = $this->preflightBook($userId, $bookId);
		$prefs = $this->accounts->getPreferences($userId);
		$template = $this->templates->resolve($userId, $templateId, $recipient['templateId'], $prefs['defaultTemplateId']);
		$values = $this->templateValues($book, $provider);
		$kindle = ((string)$recipient['deviceType']) === 'kindle';
		$subject = $kindle
			? (string)$resolved['subject']
			: MailTemplateRenderer::subject((string)$template['subject'], $values);
		$body = MailTemplateRenderer::body((string)$template['body'], $values);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_SENDS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$resolved['fileId'], IQueryBuilder::PARAM_INT),
			'recipient_id' => $qb->createNamedParameter($recipientId, IQueryBuilder::PARAM_INT),
			'provider_id' => $qb->createNamedParameter((int)$provider['id'], IQueryBuilder::PARAM_INT),
			'to_address' => $qb->createNamedParameter((string)$recipient['email']),
			'subject' => $qb->createNamedParameter($subject),
			'body' => $qb->createNamedParameter($body),
			'status' => $qb->createNamedParameter('verifying'),
			'attempts' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'attachment_name' => $qb->createNamedParameter(null),
			'attachment_size' => $qb->createNamedParameter((int)$resolved['size'], IQueryBuilder::PARAM_INT),
			'idempotency_key' => $qb->createNamedParameter($key),
			'next_attempt_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e) || $key === null) {
				throw $e;
			}
			$existing = $this->findByKey($userId, $key);
			if ($existing !== null) {
				return $this->normalizeSend($existing);
			}
			throw $e;
		}
		$id = (int)$qb->getLastInsertId();
		// Budget verified after insert (not before): a pre-insert count is
		// check-then-act and concurrency defeats it — see MailBudgetService.
		try {
			$this->budget->verifyQueued($userId, (string)$recipient['email']);
		} catch (\Throwable $e) {
			$this->deleteUnverifiedSend($id);
			throw $e;
		}
		$this->markPending($id);
		$this->audit->log($userId, 'email.queued', 'mail_send', (string)$id, ['bookId' => $bookId, 'recipientId' => $recipientId, 'format' => $resolved['format']]);
		return $this->getSend($userId, $id);
	}

	/**
	 * FM-15: fan out one book to every member of a recipient group. Members are
	 * deduped by address+device; each queued row keeps its own idempotency key.
	 *
	 * @return array{sends:list<array<string,mixed>>,skipped:int}
	 */
	public function sendToGroup(string $userId, int $bookId, int $groupId, ?string $overrideFormat = null, ?string $idempotencyKey = null, ?int $templateId = null): array
	{
		$recipients = $this->accounts->groupRecipients($userId, $groupId);
		if ($recipients === []) {
			throw new ValidationException('This group has no recipients yet.', ['groupId' => 'empty']);
		}
		// Legacy groups created before the write-side cap can still be oversized —
		// bound the fan-out at read time too, not only at membership creation.
		if (count($recipients) > MailAccountService::MAX_GROUP_MEMBERS) {
			throw new ValidationException(
				'This group is too large to send to in one go — split it into smaller groups.',
				['groupId' => 'too_large'],
			);
		}
		$seen = [];
		$sends = [];
		$skipped = 0;
		foreach ($recipients as $recipient) {
			$identity = strtolower((string)$recipient['email']) . '|' . (string)$recipient['deviceType'];
			if (isset($seen[$identity])) {
				$skipped++;
				continue;
			}
			$seen[$identity] = true;
			try {
				$sends[] = $this->send(
					$userId,
					$bookId,
					(int)$recipient['id'],
					$overrideFormat,
					$idempotencyKey !== null ? $idempotencyKey . ':' . (int)$recipient['id'] : null,
					$templateId,
				);
			} catch (ValidationException $e) {
				// One incompatible member must not abort the whole group.
				$skipped++;
			}
		}
		return ['sends' => $sends, 'skipped' => $skipped];
	}

	/**
	 * Process due sends. Called by the background job; also callable on demand.
	 *
	 * @return array{processed:int,sent:int,failed:int,retried:int}
	 */
	public function process(int $limit = 20): array
	{
		$limit = max(1, min(100, $limit));
		$now = time();
		// Reclaim rows whose worker died mid-send.
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_SENDS)
			->set('status', $qb->createNamedParameter('pending'))
			->where($qb->expr()->eq('status', $qb->createNamedParameter('working')))
			->andWhere($qb->expr()->lt('updated_at', $qb->createNamedParameter($now - self::STALE_WORKING_SECONDS, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		// Rows interrupted between queue-insert and budget verify can never
		// become sendable — retire them as failed, never silently to pending.
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_SENDS)
			->set('status', $qb->createNamedParameter('failed'))
			->set('error_code', $qb->createNamedParameter('budget_interrupted'))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('status', $qb->createNamedParameter('verifying')))
			->andWhere($qb->expr()->lt('updated_at', $qb->createNamedParameter($now - self::STALE_VERIFYING_SECONDS, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->lte('next_attempt_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$stats = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'retried' => 0];
		foreach ($rows as $row) {
			if (!$this->claim((int)$row['id'])) {
				continue;
			}
			$stats['processed']++;
			$outcome = $this->attempt($row);
			$stats[$outcome === 'sent' ? 'sent' : ($outcome === 'retry' ? 'retried' : 'failed')]++;
		}
		return $stats;
	}

	private function claim(int $id): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_SENDS)
			->set('status', $qb->createNamedParameter('working'))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')));
		return $qb->executeStatement() === 1;
	}

	/** @param array<string,mixed> $row */
	private function attempt(array $row): string
	{
		$id = (int)$row['id'];
		$userId = (string)$row['user_id'];
		$attempts = (int)$row['attempts'] + 1;
		try {
			$source = $this->files->resolveReadableFile($userId, (int)$row['file_id'], true);
			$provider = $row['provider_id'] !== null ? $this->accounts->getProvider($userId, (int)$row['provider_id']) : $this->accounts->defaultProvider($userId);
			if ($provider === null) {
				throw new \RuntimeException('no_provider');
			}
			$message = $this->mailer->createMessage();
			$from = [(string)$provider['fromAddress']];
			if ($provider['fromName'] !== null && $provider['fromName'] !== '') {
				$from = [(string)$provider['fromAddress'] => (string)$provider['fromName']];
			}
			$message->setFrom($from)
				->setTo([(string)$row['to_address']])
				->setSubject((string)$row['subject'])
				->setPlainBody((string)($row['body'] ?? ''));
			$attachment = $this->attachmentFrom($source);
			$message->attach($attachment['attachment']);
			try {
				$this->mailer->send($message);
			} finally {
				@unlink($attachment['path']);
			}
			$this->finish($id, 'sent', $attempts, null, null, $attachment['name']);
			return 'sent';
		} catch (\Throwable $e) {
			$code = $this->classify($e);
			$decision = MailRetryPolicy::decide($attempts, $code);
			$this->finish($id, $decision['final'] ? 'failed' : 'pending', $attempts, $code, $e::class, null, $decision['delay']);
			$this->logger->warning('BookCheck email send failed', ['sendId' => $id, 'errorCode' => $code, 'errorClass' => $e::class, 'retry' => $decision['retry']]);
			return $decision['retry'] ? 'retry' : 'failed';
		}
	}

	/** @return array<string,mixed> */
	private function preflightBook(string $userId, int $bookId): array
	{
		// EmailPreflightService already enforced book ownership; read the
		// fields the template lexicon needs from the same owner-scoped row.
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id', 'b.title', 'b.authors_json', 'b.format', 'm.series', 'm.series_index', 'm.publisher', 'm.published_at', 'm.language', 'm.identifiers_json', 'm.page_count')
			->from(Schema::USER_BOOKS, 'b')
			->leftJoin('b', Schema::FILE_META, 'm', $qb->expr()->eq('b.file_meta_id', 'm.id'))
			->where($qb->expr()->eq('b.id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/**
	 * @param array<string,mixed> $book
	 * @param array<string,mixed> $provider
	 * @return array<string,mixed>
	 */
	private function templateValues(array $book, array $provider): array
	{
		$authors = json_decode((string)($book['authors_json'] ?? '[]'), true);
		$isbn = null;
		$identifiers = json_decode((string)($book['identifiers_json'] ?? '[]'), true);
		foreach (is_array($identifiers) ? $identifiers : [] as $identifier) {
			if (($identifier['canonicalIsbn13'] ?? null) !== null) {
				$isbn = (string)$identifier['canonicalIsbn13'];
				break;
			}
		}
		return [
			'title' => (string)($book['title'] ?? ''),
			'authors' => is_array($authors) ? array_values(array_map('strval', $authors)) : [],
			'author' => is_array($authors) && $authors !== [] ? (string)$authors[0] : '',
			'series' => $book['series'] ?? '',
			'seriesName' => $book['series'] ?? '',
			'seriesIndex' => $book['series_index'] ?? '',
			'format' => strtoupper((string)($book['format'] ?? '')),
			'pageCount' => $book['page_count'] ?? '',
			'publisher' => $book['publisher'] ?? '',
			'publishedYear' => $book['published_at'] !== null && $book['published_at'] !== '' ? mb_substr((string)$book['published_at'], 0, 4) : '',
			'isbn' => $isbn ?? '',
			'language' => $book['language'] ?? '',
			'senderName' => (string)($provider['fromName'] ?? $provider['fromAddress'] ?? ''),
			'appUrl' => '',
			'coverUrl' => '',
		];
	}

	/** @return array{attachment:\OCP\Mail\IAttachment,path:string,name:string} */
	private function attachmentFrom(\OCP\Files\File $source): array
	{
		$name = $this->safeName($source->getName());
		$tmp = tempnam(sys_get_temp_dir(), 'bkc-mail-');
		if ($tmp === false) {
			throw new \RuntimeException('temp_unavailable');
		}
		@chmod($tmp, 0600);
		try {
			$in = $this->files->openReadStream($source);
			$out = fopen($tmp, 'wb');
			if ($out === false) {
				fclose($in);
				throw new \RuntimeException('temp_unwritable');
			}
			try {
				$copied = stream_copy_to_stream($in, $out, self::MAX_ATTACHMENT_BYTES + 1);
			} finally {
				fclose($in);
				fclose($out);
			}
			if ($copied === false || $copied > self::MAX_ATTACHMENT_BYTES) {
				throw new \RuntimeException('attachment_too_large');
			}
		} catch (\Throwable $e) {
			@unlink($tmp);
			throw $e;
		}
		$contentType = $this->mimeFor($name);
		return ['attachment' => $this->mailer->createAttachmentFromPath($tmp, $contentType)->setFilename($name), 'path' => $tmp, 'name' => $name];
	}

	private function finish(int $id, string $status, int $attempts, ?string $errorCode, ?string $errorMessage, ?string $attachmentName, int $retryDelay = 0): void
	{
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_SENDS)
			->set('status', $qb->createNamedParameter($status))
			->set('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT))
			->set('error_code', $qb->createNamedParameter($errorCode))
			->set('error_message', $qb->createNamedParameter($errorMessage !== null ? mb_substr($errorMessage, 0, 500) : null))
			->set('attachment_name', $qb->createNamedParameter($attachmentName))
			->set('next_attempt_at', $qb->createNamedParameter($now + $retryDelay, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('sent_at', $qb->createNamedParameter($status === 'sent' ? $now : null, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function classify(\Throwable $e): string
	{
		$message = strtolower($e->getMessage());
		if ($e instanceof NotFoundException) {
			return 'source_unavailable';
		}
		if (str_contains($message, 'attachment_too_large')) {
			return 'attachment_too_large';
		}
		if (str_contains($message, 'no_provider')) {
			return 'no_provider';
		}
		if (str_contains($message, 'address') || str_contains($message, 'recipient')) {
			return 'invalid_address';
		}
		if (str_contains($message, 'auth')) {
			return 'authentication_failed';
		}
		return 'smtp_error';
	}

	/* ---------------------------------- reads ---------------------------------- */

	/** @return array<string,mixed> */
	public function getSend(string $userId, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalizeSend($row);
	}

	/** @return list<array<string,mixed>> */
	public function history(string $userId, int $limit = 50): array
	{
		$limit = max(1, min(100, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalizeSend($row), $rows);
	}

	/** @return array<string,mixed> */
	public function resend(string $userId, int $sendId): array
	{
		$row = $this->getSend($userId, $sendId);
		if (!in_array($row['status'], ['failed', 'sent'], true)) {
			throw new ValidationException('This send is still in progress.', ['send' => 'pending']);
		}
		$body = $this->sendBody($userId, $sendId);
		// Replay-safe: one resend row per original send — a double-click or client
		// retry returns the existing row instead of queueing a duplicate mail.
		$key = 'resend:' . $sendId;
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_SENDS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'book_id' => $qb->createNamedParameter((int)$row['bookId'], IQueryBuilder::PARAM_INT),
			'file_id' => $qb->createNamedParameter((int)$row['fileId'], IQueryBuilder::PARAM_INT),
			'recipient_id' => $qb->createNamedParameter((int)$row['recipientId'], IQueryBuilder::PARAM_INT),
			'provider_id' => $qb->createNamedParameter($row['providerId'], IQueryBuilder::PARAM_INT),
			'to_address' => $qb->createNamedParameter((string)$row['toAddress']),
			'subject' => $qb->createNamedParameter((string)$row['subject']),
			'body' => $qb->createNamedParameter($body),
			'status' => $qb->createNamedParameter('verifying'),
			'attempts' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'attachment_size' => $qb->createNamedParameter($row['attachmentSize'], IQueryBuilder::PARAM_INT),
			'idempotency_key' => $qb->createNamedParameter($key),
			'next_attempt_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			$existing = $this->findByKey($userId, $key);
			if ($existing !== null) {
				return $this->normalizeSend($existing);
			}
			throw $e;
		}
		$id = (int)$qb->getLastInsertId();
		// A resend is a real outbound mail — same durable budget as a fresh
		// send, verified post-insert so concurrency cannot overshoot the cap.
		try {
			$this->budget->verifyQueued($userId, (string)$row['toAddress']);
		} catch (\Throwable $e) {
			$this->deleteUnverifiedSend($id);
			throw $e;
		}
		$this->markPending($id);
		$this->audit->log($userId, 'email.resent', 'mail_send', (string)$id, ['originalSendId' => $sendId]);
		return $this->getSend($userId, $id);
	}

	/** Remove a row whose budget verification failed — never counted as sendable. */
	private function deleteUnverifiedSend(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('verifying')))
			->executeStatement();
	}

	/** Flip a verified row into the sendable queue — CAS so a deleted row can't resurrect. */
	private function markPending(int $id): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_SENDS)
			->set('status', $qb->createNamedParameter('pending'))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('verifying')))
			->executeStatement();
	}

	/** Rendered body of a send row — normalizeSend() deliberately omits it. */
	private function sendBody(string $userId, int $sendId): ?string
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('body')->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($sendId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$body = $result->fetchOne();
		$result->closeCursor();
		return $body === false ? null : (string)$body;
	}

	/** @return array<string,mixed>|null */
	private function findByKey(string $userId, string $key): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_SENDS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('idempotency_key', $qb->createNamedParameter($key)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @return array<string,mixed> */
	private function normalizeSend(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'bookId' => (int)$row['book_id'],
			'fileId' => (int)$row['file_id'],
			'recipientId' => (int)$row['recipient_id'],
			'providerId' => $row['provider_id'] !== null ? (int)$row['provider_id'] : null,
			'toAddress' => (string)$row['to_address'],
			'subject' => (string)$row['subject'],
			'status' => (string)$row['status'],
			'attempts' => (int)$row['attempts'],
			'errorCode' => $row['error_code'] !== null ? (string)$row['error_code'] : null,
			'attachmentName' => $row['attachment_name'] !== null ? (string)$row['attachment_name'] : null,
			'attachmentSize' => $row['attachment_size'] !== null ? (int)$row['attachment_size'] : null,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'sentAt' => $row['sent_at'] !== null ? (int)$row['sent_at'] : null,
		];
	}

	private function safeName(string $name): string
	{
		$name = str_replace(["\r", "\n", "\0", '"', '\\', '/'], '', $name);
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		return $name !== '' ? mb_substr($name, 0, 150) : 'book.bin';
	}

	private function mimeFor(string $name): string
	{
		return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
			'epub' => 'application/epub+zip',
			'pdf' => 'application/pdf',
			'mobi' => 'application/x-mobipocket-ebook',
			'azw3', 'azw' => 'application/vnd.amazon.ebook',
			'fb2' => 'application/x-fictionbook+xml',
			'cbz' => 'application/vnd.comicbook+zip',
			'cbr' => 'application/vnd.comicbook-rar',
			'cb7' => 'application/x-cb7',
			'djvu' => 'image/vnd.djvu',
			'txt' => 'text/plain',
			default => 'application/octet-stream',
		};
	}
}
