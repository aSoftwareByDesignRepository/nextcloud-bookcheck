<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ConflictException;
use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Flow\FlowEvents;
use OCA\BookCheck\Util\RequestStateMachine;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-16: Book Requests queue.
 *
 * The queue is fully usable without any connector: request → approve →
 * manual fulfill against a library/dock book. Sources and download clients are
 * deliberately absent from this service (zero bundled sources, NN-03).
 *
 * Permissions in this slice: every app user may request/watch/cancel their own;
 * App Admin is the moderator (fine-grained request roles are recorded OPEN).
 */
class RequestService
{
	private const MAX_LIMIT = 100;

	public function __construct(
		private IDBConnection $db,
		private RequestStateMachine $machine,
		private AccessControlService $access,
		private BookService $books,
		private AuditService $audit,
		private FlowEvents $flowEvents,
	) {
	}

	/** @return array<string,mixed> */
	public function create(string $userId, array $input): array
	{
		$title = $this->text($input['title'] ?? '');
		$author = $this->text($input['author'] ?? '');
		$isbn = $this->text($input['isbn'] ?? '');
		$medium = $this->text($input['medium'] ?? 'ebook');
		$language = $this->text($input['language'] ?? 'en') ?: 'en';
		$note = $this->text($input['note'] ?? '');

		$bookIdRaw = $input['bookId'] ?? null;
		if (is_int($bookIdRaw) || (is_string($bookIdRaw) && ctype_digit($bookIdRaw))) {
			$book = $this->books->getBook($userId, (int)$bookIdRaw);
			$title = $title !== '' ? $title : (string)$book['title'];
			$author = $author !== '' ? $author : implode(', ', $book['authors']);
		}
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ValidationException('Enter a title for the book you are looking for.', ['title' => 'invalid']);
		}
		if (!in_array($medium, ['ebook', 'audiobook'], true)) {
			throw new ValidationException('Choose e-book or audiobook.', ['medium' => 'invalid']);
		}
		if (mb_strlen($language) < 2 || mb_strlen($language) > 16) {
			$language = 'en';
		}
		if (mb_strlen($note) > 2000) {
			throw new ValidationException('The note is too long.', ['note' => 'too_long']);
		}
		$destinationLibraryId = null;
		$destinationRaw = $input['destinationLibraryId'] ?? null;
		if (is_int($destinationRaw) || (is_string($destinationRaw) && ctype_digit($destinationRaw))) {
			$library = $this->loadLibrary($userId, (int)$destinationRaw);
			$destinationLibraryId = (int)$library['id'];
		}

		// Duplicate work+medium by another requester → join watchers instead.
		if ($title !== '') {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from(Schema::REQUESTS)
				->where($qb->expr()->eq('medium', $qb->createNamedParameter($medium)))
				->andWhere($qb->expr()->notIn('state', $qb->createNamedParameter(RequestStateMachine::SETTLED, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->eq($qb->func()->lower('title'), $qb->createNamedParameter(mb_strtolower($title))))
				->orderBy('id', 'ASC')->setMaxResults(1);
			$result = $qb->executeQuery();
			$existing = $result->fetch();
			$result->closeCursor();
			if ($existing !== false) {
				if ((string)$existing['user_id'] !== $userId) {
					$this->addWatcher($userId, (int)$existing['id']);
				}
				return $this->get($userId, (int)$existing['id']) + ['joinedExisting' => true];
			}
		}

		$now = time();
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::REQUESTS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'title' => $qb->createNamedParameter($title),
				'author' => $qb->createNamedParameter($author !== '' ? $author : null),
				'isbn' => $qb->createNamedParameter($isbn !== '' ? mb_substr($isbn, 0, 32) : null),
				'medium' => $qb->createNamedParameter($medium),
				'language' => $qb->createNamedParameter($language),
				'note' => $qb->createNamedParameter($note !== '' ? $note : null),
				'state' => $qb->createNamedParameter(RequestStateMachine::PENDING),
				'destination_library_id' => $qb->createNamedParameter($destinationLibraryId, IQueryBuilder::PARAM_INT),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$id = (int)$qb->getLastInsertId();
			$this->addWatcher($userId, $id);
			$this->event($id, $userId, 'created', ['title' => $title, 'medium' => $medium]);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'request.created', 'request', (string)$id, ['medium' => $medium]);
		return $this->get($userId, $id);
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listForUser(string $userId, bool $all = false, ?string $state = null, int $limit = 50): array
	{
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')->from(Schema::REQUESTS, 'r');
		if ($all) {
			if (!$this->access->canManageLibrary($userId)) {
				throw new NotFoundException();
			}
		} else {
			$qb->leftJoin('r', Schema::REQ_WATCHERS, 'w', $qb->expr()->andX(
				$qb->expr()->eq('w.request_id', 'r.id'),
				$qb->expr()->eq('w.user_id', $qb->createNamedParameter($userId)),
			))->where($qb->expr()->orX(
				$qb->expr()->eq('r.user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('w.user_id', $qb->createNamedParameter($userId)),
			));
		}
		if ($state !== null && in_array($state, RequestStateMachine::STATES, true)) {
			$qb->andWhere($qb->expr()->eq('r.state', $qb->createNamedParameter($state)));
		}
		$qb->orderBy('r.updated_at', 'DESC')->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[] = $this->serialize($userId, $row, $this->watcherCount((int)$row['id']), $this->isWatching($userId, (int)$row['id']));
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public function get(string $userId, int $requestId): array
	{
		$row = $this->loadVisible($userId, $requestId);
		$data = $this->serialize($userId, $row, $this->watcherCount($requestId), $this->isWatching($userId, $requestId));
		$data['events'] = $this->eventsFor($userId, $requestId);
		return $data;
	}

	/** @return array<string,mixed> */
	public function join(string $userId, int $requestId): array
	{
		$row = $this->loadVisible($userId, $requestId);
		if ($this->machine->isSettled((string)$row['state'])) {
			throw new ConflictException('This request is already settled.', ['code' => 'request_settled']);
		}
		$this->addWatcher($userId, $requestId);
		return $this->get($userId, $requestId);
	}

	/** Watchers leave without cancelling the request; the requester cannot leave. */
	public function leave(string $userId, int $requestId): void
	{
		$row = $this->loadVisible($userId, $requestId);
		if ((string)$row['user_id'] === $userId) {
			throw new ValidationException('You own this request. Cancel it instead.', ['request' => 'owner']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::REQ_WATCHERS)
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->event($requestId, $userId, 'left');
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	public function transition(string $userId, int $requestId, string $to, ?string $note = null, array $extra = []): array
	{
		$row = $this->loadVisible($userId, $requestId);
		$from = (string)$row['state'];
		$role = $this->roleFor($userId, $row);
		if ($this->machine->isSettled($from)) {
			throw new ConflictException('This request is already settled.', ['code' => 'request_settled']);
		}
		if (!$this->machine->canRoleTransition($role, $from, $to)) {
			throw new ForbiddenException('Your role does not allow that action.');
		}
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::REQUESTS)
			->set('state', $qb->createNamedParameter($to))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('settled_at', $qb->createNamedParameter($this->machine->isSettled($to) ? $now : null, IQueryBuilder::PARAM_INT));
		if ($role === RequestStateMachine::ROLE_MODERATOR) {
			$qb->set('moderator_id', $qb->createNamedParameter($userId));
			if ($note !== null && trim($note) !== '') {
				$qb->set('moderator_note', $qb->createNamedParameter(mb_substr(trim($note), 0, 2000)));
			}
		}
		if (isset($extra['book_id'])) {
			$qb->set('book_id', $qb->createNamedParameter((int)$extra['book_id'], IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($from)));
		$updated = $qb->executeStatement();
		if ($updated === 0) {
			// Two writers read the same state: the CAS update lets exactly one
			// win, and the loser must not append a duplicate event.
			throw new ConflictException('This request changed in the meantime. Reload and try again.', ['code' => 'request_state_changed']);
		}
		$this->event($requestId, $userId, $to, ['from' => $from, 'note' => $note]);
		$this->audit->log($userId, 'request.' . $to, 'request', (string)$requestId, ['from' => $from]);
		if ($to === RequestStateMachine::AVAILABLE) {
			$this->flowEvents->requestAvailable($userId, $requestId);
		}
		return $this->get($userId, $requestId);
	}

	/** Manual fulfillment: close an approved request against an existing book. */
	public function closeAgainstBook(string $userId, int $requestId, int $bookId): array
	{
		$this->books->getBook($userId, $bookId); // must be accessible to the moderator
		return $this->transition($userId, $requestId, RequestStateMachine::AVAILABLE, null, ['book_id' => $bookId]);
	}

	public function deleteSettled(string $userId, int $requestId): void
	{
		$row = $this->loadVisible($userId, $requestId);
		if (!$this->machine->isSettled((string)$row['state'])) {
			throw new ConflictException('Only settled requests can be deleted.', ['code' => 'request_not_settled']);
		}
		if ($this->roleFor($userId, $row) !== RequestStateMachine::ROLE_MODERATOR) {
			throw new ForbiddenException('Only a moderator can delete requests.');
		}
		$this->db->beginTransaction();
		try {
			foreach ([Schema::REQ_WATCHERS, Schema::REQ_EVENTS] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)
					->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::REQUESTS)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'request.deleted', 'request', (string)$requestId, []);
	}

	private function addWatcher(string $userId, int $requestId): void
	{
		if ($this->isWatching($userId, $requestId)) {
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::REQ_WATCHERS)->values([
				'request_id' => $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT),
				'user_id' => $qb->createNamedParameter($userId),
				'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->event($requestId, $userId, 'joined');
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Idempotent join.
		}
	}

	private function isWatching(string $userId, int $requestId): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::REQ_WATCHERS)
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false;
	}

	private function watcherCount(int $requestId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::REQ_WATCHERS)
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** @param array<string,mixed> $row */
	private function roleFor(string $userId, array $row): string
	{
		if ($this->access->canManageLibrary($userId)) {
			return RequestStateMachine::ROLE_MODERATOR;
		}
		return (string)$row['user_id'] === $userId ? RequestStateMachine::ROLE_OWNER : 'none';
	}

	/** @return array<string,mixed> */
	private function loadVisible(string $userId, int $requestId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::REQUESTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$visible = (string)$row['user_id'] === $userId
			|| $this->isWatching($userId, $requestId)
			|| $this->access->canManageLibrary($userId);
		if (!$visible) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function loadLibrary(string $userId, int $libraryId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::LIBRARIES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($libraryId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return list<array<string,mixed>> */
	private function eventsFor(string $userId, int $requestId): array
	{
		if (!$this->access->canManageLibrary($userId)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::REQ_EVENTS)
			->where($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => [
			'id' => (int)$row['id'],
			'actorId' => $row['actor_id'] !== null ? (string)$row['actor_id'] : null,
			'event' => (string)$row['event'],
			'detail' => $row['detail_json'] !== null ? json_decode((string)$row['detail_json'], true) : null,
			'createdAt' => (int)$row['created_at'],
		], $rows);
	}

	/** @param array<string,mixed> $detail */
	private function event(int $requestId, ?string $actorId, string $event, array $detail = []): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::REQ_EVENTS)->values([
			'request_id' => $qb->createNamedParameter($requestId, IQueryBuilder::PARAM_INT),
			'actor_id' => $qb->createNamedParameter($actorId),
			'event' => $qb->createNamedParameter($event),
			'detail_json' => $qb->createNamedParameter($detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
			'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function serialize(string $userId, array $row, int $watcherCount, bool $watching): array
	{
		return [
			'id' => (int)$row['id'],
			'requesterId' => (string)$row['user_id'],
			'title' => (string)$row['title'],
			'author' => $row['author'] ?? null,
			'isbn' => $row['isbn'] ?? null,
			'medium' => (string)$row['medium'],
			'language' => (string)$row['language'],
			'note' => $row['note'] ?? null,
			'state' => (string)$row['state'],
			'stateLabelKey' => $this->machine->outcomeKey((string)$row['state']),
			'moderatorNote' => $row['moderator_note'] ?? null,
			'bookId' => $row['book_id'] !== null ? (int)$row['book_id'] : null,
			'destinationLibraryId' => $row['destination_library_id'] !== null ? (int)$row['destination_library_id'] : null,
			'watcherCount' => $watcherCount,
			'watching' => $watching,
			'isRequester' => (string)$row['user_id'] === $userId,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
			'settledAt' => $row['settled_at'] !== null ? (int)$row['settled_at'] : null,
		];
	}

	private function text(mixed $value): string
	{
		if (is_string($value)) {
			return trim($value);
		}
		if (is_int($value) || is_float($value)) {
			return trim((string)$value);
		}
		return '';
	}
}
