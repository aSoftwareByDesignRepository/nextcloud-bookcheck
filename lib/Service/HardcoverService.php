<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\SecretUnavailableException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\HardcoverMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-14: user-scoped Hardcover sync.
 *
 * The token is encrypted at rest and write-only. Matching follows one fixed
 * order; the queue coalesces per user+book and is serialized per user. Pull
 * is a preview first and never overwrites a non-Unread local status.
 */
class HardcoverService
{
	public const DEFAULT_TRIGGERS = ['status' => true, 'progress' => true, 'rating' => true];
	public const MAX_ATTEMPTS = 5;

	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private ProgressService $progress,
		private HardcoverClient $client,
		private SecretCipher $cipher,
		private IntegrationPermissionService $permissions,
		private AuditService $audit,
	) {
	}

	/** @return array<string,mixed> */
	public function state(string $userId): array
	{
		$row = $this->stateRow($userId);
		$triggers = $row !== null ? $this->decodeJson($row['triggers_json']) : [];
		return [
			'hasToken' => $row !== null && $row['token_encrypted'] !== null && $row['token_encrypted'] !== '',
			'tokenValid' => $row !== null && (int)$row['token_valid'] === 1,
			'enabled' => $row === null || (int)$row['enabled'] === 1,
			'scope' => (string)($row['scope'] ?? 'all'),
			'privacy' => (string)($row['privacy'] ?? 'private'),
			'triggers' => array_merge(self::DEFAULT_TRIGGERS, is_array($triggers) ? $triggers : []),
			'lastSyncAt' => $row['last_sync_at'] !== null ? (int)$row['last_sync_at'] : null,
			'permission' => $this->permissions->isAllowed($userId, IntegrationPermissionService::HARDCOVER),
		];
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function saveSettings(string $userId, array $input): array
	{
		$row = $this->stateRow($userId);
		$tokenEncrypted = $row['token_encrypted'] ?? null;
		$tokenValid = (int)($row['token_valid'] ?? 0);
		$tokenChanged = false;
		if (array_key_exists('token', $input)) {
			$token = HardcoverMapper::normalizeToken((string)$input['token']);
			if ($token !== '') {
				$tokenEncrypted = $this->cipher->encrypt($token);
				$tokenValid = 0;
				$tokenChanged = true;
			}
		}
		$enabled = array_key_exists('enabled', $input) ? $this->boolValue($input['enabled']) : ($row === null || (int)$row['enabled'] === 1);
		$scope = array_key_exists('scope', $input) ? (string)$input['scope'] : (string)($row['scope'] ?? 'all');
		if (!in_array($scope, ['all', 'selected'], true)) {
			throw new ValidationException('Choose a sync scope.', ['scope' => 'invalid']);
		}
		$privacy = array_key_exists('privacy', $input) ? (string)$input['privacy'] : (string)($row['privacy'] ?? 'private');
		if (!in_array($privacy, ['public', 'followers', 'private'], true)) {
			throw new ValidationException('Choose a privacy setting.', ['privacy' => 'invalid']);
		}
		$triggers = $row !== null ? $this->decodeJson($row['triggers_json']) : [];
		foreach (self::DEFAULT_TRIGGERS as $key => $default) {
			if (is_array($input['triggers'] ?? null) && array_key_exists($key, $input['triggers'])) {
				$triggers[$key] = $this->boolValue($input['triggers'][$key]);
			}
		}
		$now = time();
		if ($row === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::HC_STATE)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'token_encrypted' => $qb->createNamedParameter($tokenEncrypted),
				'token_valid' => $qb->createNamedParameter($tokenValid, IQueryBuilder::PARAM_INT),
				'enabled' => $qb->createNamedParameter($enabled ? 1 : 0, IQueryBuilder::PARAM_INT),
				'scope' => $qb->createNamedParameter($scope),
				'triggers_json' => $qb->createNamedParameter((string)json_encode(array_merge(self::DEFAULT_TRIGGERS, $triggers))),
				'privacy' => $qb->createNamedParameter($privacy),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} else {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::HC_STATE)
				->set('token_encrypted', $qb->createNamedParameter($tokenEncrypted))
				->set('token_valid', $qb->createNamedParameter($tokenValid, IQueryBuilder::PARAM_INT))
				->set('enabled', $qb->createNamedParameter($enabled ? 1 : 0, IQueryBuilder::PARAM_INT))
				->set('scope', $qb->createNamedParameter($scope))
				->set('triggers_json', $qb->createNamedParameter((string)json_encode(array_merge(self::DEFAULT_TRIGGERS, $triggers))))
				->set('privacy', $qb->createNamedParameter($privacy))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		$this->audit->log($userId, 'hardcover.settings_saved', 'user', $userId, ['tokenChanged' => $tokenChanged, 'enabled' => $enabled]);
		return $this->state($userId);
	}

	/** @return array{ok:bool,message:string} */
	public function validateToken(string $userId): array
	{
		$row = $this->stateRow($userId);
		$token = $this->token($row);
		$result = $this->client->validateToken($token);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::HC_STATE)
			->set('token_valid', $qb->createNamedParameter($result['ok'] ? 1 : 0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'hardcover.token_validated', 'user', $userId, ['ok' => $result['ok']]);
		return ['ok' => $result['ok'], 'message' => $result['message']];
	}

	/** @return array<string,mixed> */
	public function summary(string $userId): array
	{
		$state = $this->state($userId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('status', $qb->func()->count('id', 'rows'))->from(Schema::HC_QUEUE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->groupBy('status');
		$result = $qb->executeQuery();
		$queue = [];
		foreach ($result->fetchAll() as $row) {
			$queue[(string)$row['status']] = (int)$row['rows'];
		}
		$result->closeCursor();
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'rows'))->from(Schema::HC_MATCHES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNotNull('hardcover_book_id'));
		$result = $qb->executeQuery();
		$matched = (int)$result->fetchOne();
		$result->closeCursor();
		$state['queue'] = $queue;
		$state['matchedBooks'] = $matched;
		return $state;
	}

	public function enqueue(string $userId, int $bookId, string $reason = 'manual'): void
	{
		$state = $this->state($userId);
		if (!$state['enabled'] || !$state['hasToken']) {
			return;
		}
		$this->books->getBook($userId, $bookId); // owner-scoped
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::HC_QUEUE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		if ($id !== false && $id !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::HC_QUEUE)
				->set('reason', $qb->createNamedParameter($reason))
				->set('status', $qb->createNamedParameter('pending'))
				->set('next_attempt_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::HC_QUEUE)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'reason' => $qb->createNamedParameter($reason),
				'attempts' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'next_attempt_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'status' => $qb->createNamedParameter('pending'),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
		}
	}

	/**
	 * Serialized per user; a failed item retries with bounded backoff.
	 *
	 * @return array{processed:int,sent:int,failed:int,noMatch:int}
	 */
	public function processQueue(string $userId, int $limit = 10): array
	{
		$state = $this->state($userId);
		$out = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'noMatch' => 0];
		if (!$state['enabled'] || !$state['hasToken']) {
			return $out;
		}
		$token = $this->token($this->stateRow($userId));
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::HC_QUEUE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('pending')))
			->andWhere($qb->expr()->lte('next_attempt_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')->setMaxResults(max(1, min(50, $limit)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			$claimed = $this->db->getQueryBuilder();
			$claimed->update(Schema::HC_QUEUE)
				->set('status', $claimed->createNamedParameter('running'))
				->set('updated_at', $claimed->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($claimed->expr()->eq('id', $claimed->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($claimed->expr()->eq('status', $claimed->createNamedParameter('pending')));
			if ($claimed->executeStatement() !== 1) {
				continue;
			}
			$out['processed']++;
			try {
				$book = $this->books->getBook($userId, (int)$row['book_id']);
				$progress = $this->progress->getProgress($userId, (int) $book['id']);
				if (!HardcoverMapper::isEligibleStatus((string)($progress['status'] ?? $book['status'] ?? 'unread'))) {
					$this->finishQueue((int)$row['id'], 'done', null);
					continue;
				}
				$match = $this->matchBook($userId, $token, $book);
				if (isset($match['error'])) {
					$out['noMatch']++;
					$this->retryQueue((int)$row['id'], (int)$row['attempts'], $match['error']);
					continue;
				}
				$input = HardcoverMapper::buildUpdateInput($book, $progress, $match, (string)$state['privacy']);
				if ($input === []) {
					$this->finishQueue((int)$row['id'], 'done', null);
					continue;
				}
				$sent = $this->client->syncUserBook($token, $input);
				if ($sent['ok']) {
					$out['sent']++;
					$this->finishQueue((int)$row['id'], 'done', null);
				} else {
					$out['failed']++;
					$this->retryQueue((int)$row['id'], (int)$row['attempts'], (string)$sent['error']);
				}
			} catch (NotFoundException) {
				$this->finishQueue((int)$row['id'], 'failed', 'not_found');
			} catch (\Throwable) {
				$out['failed']++;
				$this->retryQueue((int)$row['id'], (int)$row['attempts'], 'server_error');
			}
		}
		$this->touchLastSync($userId);
		return $out;
	}

	/**
	 * Enqueue everything changed since the last run, honoring scope/triggers.
	 *
	 * @return int number enqueued
	 */
	public function enqueueRecent(string $userId, int $limit = 100): int
	{
		$state = $this->state($userId);
		if (!$state['enabled'] || !$state['hasToken']) {
			return 0;
		}
		$since = (int)($state['lastSyncAt'] ?? 0);
		$qb = $this->db->getQueryBuilder();
		$qb->select('book_id')->from(Schema::PROGRESS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->gt('updated_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$bookIds = array_map(static fn(array $row): int => (int)$row['book_id'], $result->fetchAll());
		$result->closeCursor();
		$count = 0;
		foreach ($bookIds as $bookId) {
			if ($state['scope'] === 'selected' && !$this->hasMatch($userId, $bookId)) {
				continue;
			}
			$this->enqueue($userId, $bookId, 'progress');
			$count++;
		}
		return $count;
	}

	/** @param array<string,mixed> $book @return array<string,mixed> */
	public function matchBook(string $userId, #[\SensitiveParameter] string $token, array $book): array
	{
		$cached = $this->matchRow($userId, (int)$book['id']);
		if ($cached !== null && $cached['hardcover_book_id'] !== null && $cached['error_code'] === null) {
			return ['hardcover_book_id' => (int)$cached['hardcover_book_id'], 'hardcover_slug' => $cached['hardcover_slug'], 'page_count' => $cached['page_count'] !== null ? (int)$cached['page_count'] : null, 'match_source' => 'cached'];
		}
		$identifiers = is_array($book['identifiers'] ?? null) ? $book['identifiers'] : [];
		$providerId = $identifiers['hardcover'] ?? $identifiers['hardcover_id'] ?? null;
		if (is_numeric($providerId)) {
			return $this->saveMatch($userId, (int)$book['id'], (int)$providerId, null, 'provider_id', null);
		}
		$isbn13 = HardcoverMapper::isbn($identifiers, 'isbn13');
		if ($isbn13 !== null) {
			$found = $this->searchFirst($token, $isbn13);
			if ($found !== null) {
				return $this->saveMatch($userId, (int)$book['id'], $found['id'], $found['slug'], 'isbn13', $found['pageCount']);
			}
		}
		$isbn10 = HardcoverMapper::isbn($identifiers, 'isbn10');
		if ($isbn10 !== null) {
			$found = $this->searchFirst($token, $isbn10);
			if ($found !== null) {
				return $this->saveMatch($userId, (int)$book['id'], $found['id'], $found['slug'], 'isbn10', $found['pageCount']);
			}
		}
		$authors = is_array($book['authors'] ?? null) ? $book['authors'] : [];
		$query = trim((string)$book['title'] . ' ' . (string)($authors[0] ?? ''));
		if ($query !== '') {
			$found = $this->searchFirst($token, $query);
			if ($found !== null) {
				return $this->saveMatch($userId, (int)$book['id'], $found['id'], $found['slug'], 'title_author', $found['pageCount']);
			}
		}
		$this->saveMatch($userId, (int)$book['id'], null, null, '', null, 'no_match');
		return ['error' => 'no_match'];
	}

	/**
	 * Explicit user match (re-arms a no_match row).
	 *
	 * @return array<string,mixed>
	 */
	public function saveProviderId(string $userId, int $bookId, int $hardcoverBookId, ?string $slug = null): array
	{
		$this->books->getBook($userId, $bookId);
		return $this->saveMatch($userId, $bookId, $hardcoverBookId, $slug, 'provider_id', null);
	}

	/** @return array<string,mixed> */
	public function pullPreview(string $userId): array
	{
		$row = $this->stateRow($userId);
		$token = $this->token($row);
		$remote = $this->client->pullUserBooks($token);
		$books = $this->books->listBooks($userId, null, '', 200);
		$byIsbn = [];
		$byTitle = [];
		foreach ($books as $book) {
			$identifiers = is_array($book['identifiers'] ?? null) ? $book['identifiers'] : [];
			$isbn = HardcoverMapper::isbn($identifiers, 'isbn13') ?? HardcoverMapper::isbn($identifiers, 'isbn10');
			if ($isbn !== null) {
				$byIsbn[$isbn] = $book;
			}
			$authors = is_array($book['authors'] ?? null) ? $book['authors'] : [];
			$byTitle[mb_strtolower(trim((string)$book['title'])) . '|' . mb_strtolower(trim((string)($authors[0] ?? '')))] = $book;
		}
		$classified = HardcoverMapper::classifyPull($remote, $byIsbn, $byTitle);
		$classified['summary'] = array_map(static fn(array $list): int => count($list), array_filter($classified, 'is_array'));
		$classified['mutated'] = false;
		return $classified;
	}

	/**
	 * @param list<int> $hardcoverIds selected preview rows (hardcoverId)
	 * @param bool $importProgress
	 * @return array{imported:int,skipped:int}
	 */
	public function importPull(string $userId, array $hardcoverIds, bool $importProgress = false): array
	{
		$preview = $this->pullPreview($userId);
		$selected = [];
		foreach (['ready', 'review'] as $category) {
			foreach ($preview[$category] as $entry) {
				if (in_array((int)$entry['hardcoverId'], $hardcoverIds, true)) {
					$selected[] = $entry;
				}
			}
		}
		$imported = 0;
		$skipped = 0;
		foreach ($selected as $entry) {
			$bookId = (int)($entry['localBookId'] ?? 0);
			if ($bookId < 1) {
				$skipped++;
				continue;
			}
			$book = $this->books->getBook($userId, $bookId);
			if ((string)$book['status'] !== 'unread') {
				// Never overwrite an existing non-Unread status.
				$skipped++;
				continue;
			}
			$status = HardcoverMapper::hardcoverToCanonicalStatus((string)$entry['remoteStatus']) ?? 'reading';
			$this->books->updateBook($userId, $bookId, ['status' => $status]);
			if ($importProgress && $entry['remoteProgress'] !== null) {
				$percent = $book['pageCount'] ? min(100.0, ((int)$entry['remoteProgress'] / max(1, (int)$book['pageCount'])) * 100) : null;
				$current = $this->progress->getProgress($userId, $bookId);
				$this->progress->saveProgress($userId, $bookId, ['kind' => 'generic', 'progression' => $percent !== null ? $percent / 100 : 0.0], $percent, $status, 'hardcover', $current['version'] ?? null, true, 'hardcover-import:' . $entry['hardcoverId'] . ':' . $entry['remoteProgress']);
			}
			$imported++;
		}
		$this->audit->log($userId, 'hardcover.pull_imported', 'user', $userId, ['imported' => $imported, 'skipped' => $skipped, 'importProgress' => $importProgress]);
		return ['imported' => $imported, 'skipped' => $skipped];
	}

	/** @return array{books:list<array<string,mixed>>} */
	public function matches(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.*', 'b.title')->from(Schema::HC_MATCHES, 'm')
			->innerJoin('m', Schema::USER_BOOKS, 'b', $qb->expr()->eq('b.id', 'm.book_id'))
			->where($qb->expr()->eq('m.user_id', $qb->createNamedParameter($userId)))
			->orderBy('m.updated_at', 'DESC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return ['books' => $rows];
	}

	public function deleteAllForUser(string $userId): void
	{
		foreach ([Schema::HC_QUEUE, Schema::HC_MATCHES, Schema::HC_STATE] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
		}
	}

	// -------------------------------------------------------------- helpers

	/** @return array<string,mixed>|null */
	private function stateRow(string $userId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::HC_STATE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/** @param array<string,mixed>|null $row */
	private function token(#[\SensitiveParameter] ?array $row): string
	{
		if ($row === null || $row['token_encrypted'] === null || $row['token_encrypted'] === '') {
			throw new ValidationException('Save a Hardcover API token first.', ['token' => 'missing']);
		}
		try {
			return $this->cipher->decrypt((string)$row['token_encrypted']);
		} catch (SecretUnavailableException) {
			throw new ValidationException('The stored token can no longer be read. Enter it again.', ['token' => 'reenter']);
		}
	}

	/** @return array<string,mixed>|null */
	private function matchRow(string $userId, int $bookId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::HC_MATCHES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('book_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function hasMatch(string $userId, int $bookId): bool
	{
		$row = $this->matchRow($userId, $bookId);
		return $row !== null && $row['hardcover_book_id'] !== null;
	}

	/** @return array<string,mixed> */
	private function saveMatch(string $userId, int $bookId, ?int $hardcoverBookId, ?string $slug, string $source, ?int $pageCount, ?string $error = null): array
	{
		$now = time();
		$existing = $this->matchRow($userId, $bookId);
		if ($existing !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::HC_MATCHES)
				->set('hardcover_book_id', $qb->createNamedParameter($hardcoverBookId, $hardcoverBookId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
				->set('hardcover_slug', $qb->createNamedParameter($slug))
				->set('match_source', $qb->createNamedParameter($source))
				->set('page_count', $qb->createNamedParameter($pageCount, $pageCount === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
				->set('error_code', $qb->createNamedParameter($error))
				->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
		} else {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::HC_MATCHES)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'book_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
				'hardcover_book_id' => $qb->createNamedParameter($hardcoverBookId, $hardcoverBookId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'hardcover_slug' => $qb->createNamedParameter($slug),
				'match_source' => $qb->createNamedParameter($source),
				'page_count' => $qb->createNamedParameter($pageCount, $pageCount === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'error_code' => $qb->createNamedParameter($error),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		}
		if ($hardcoverBookId === null) {
			return ['error' => $error ?? 'no_match'];
		}
		return ['hardcover_book_id' => $hardcoverBookId, 'hardcover_slug' => $slug, 'page_count' => $pageCount, 'match_source' => $source];
	}

	/** @return array{id:int,slug:?string,title:string,authors:list<string>,isbn13:?string,pageCount:?int}|null */
	private function searchFirst(#[\SensitiveParameter] string $token, string $query): ?array
	{
		$results = $this->client->search($token, $query);
		return $results[0] ?? null;
	}

	private function finishQueue(int $id, string $status, ?string $error): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::HC_QUEUE)
			->set('status', $qb->createNamedParameter($status))
			->set('error_code', $qb->createNamedParameter($error))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function retryQueue(int $id, int $attempts, ?string $error): void
	{
		$attempts++;
		$status = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
		$backoff = min(3600, 30 * (2 ** max(0, $attempts - 1)));
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::HC_QUEUE)
			->set('attempts', $qb->createNamedParameter($attempts, IQueryBuilder::PARAM_INT))
			->set('status', $qb->createNamedParameter($status))
			->set('error_code', $qb->createNamedParameter($error))
			->set('next_attempt_at', $qb->createNamedParameter(time() + $backoff, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function touchLastSync(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::HC_STATE)
			->set('last_sync_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	private function boolValue(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
	}

	/** @return array<string,mixed>|list<mixed> */
	private function decodeJson(mixed $raw): array
	{
		if (!is_string($raw) || $raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}
}
