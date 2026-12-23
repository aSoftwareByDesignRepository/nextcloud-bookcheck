<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-09 + FM-27: collection CRUD, membership and grants.
 *
 * Item anchors are Nextcloud file ids. Every read intersects the anchors with
 * the requester's own accessible index before serialization, so a shared
 * collection never leaks a title/cover/count/link for an item the viewer
 * cannot access in Files (AC-FA-13).
 */
class CollectionService
{
	public function __construct(
		private IDBConnection $db,
		private CollectionAccessService $access,
		private AccessControlService $accessControl,
		private BookService $books,
		private AuditService $audit,
	) {
	}

	/**
	 * Owned + shared-with-me collections, each with the caller's role and a
	 * per-viewer visible item count (inaccessible anchors are never counted).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listForUser(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.*')->from(Schema::COLLECTIONS, 'c')
			->where($qb->expr()->eq('c.owner_user_id', $qb->createNamedParameter($userId)))
			->orderBy('c.name', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		foreach ($result->fetchAll() as $row) {
			$rows[(int)$row['id']] = $row;
		}
		$result->closeCursor();

		if ($this->access->sharingEnabled()) {
			$groups = $this->access->userGroupIds($userId);
			$qb = $this->db->getQueryBuilder();
			$qb->select('c.*')->from(Schema::COLLECTIONS, 'c')
				->innerJoin('c', Schema::COLLECTION_GRANTS, 'g', $qb->expr()->eq('g.collection_id', 'c.id'))
				->where($qb->expr()->neq('c.owner_user_id', $qb->createNamedParameter($userId)));
			$orX = $qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->eq('g.principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER)),
					$qb->expr()->eq('g.principal_id', $qb->createNamedParameter($userId)),
				),
			);
			if ($groups !== []) {
				$orX->add($qb->expr()->andX(
					$qb->expr()->eq('g.principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_GROUP)),
					$qb->expr()->in('g.principal_id', $qb->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY)),
				));
			}
			$qb->andWhere($orX)->orderBy('c.name', 'ASC');
			$result = $qb->executeQuery();
			foreach ($result->fetchAll() as $row) {
				$rows[(int)$row['id']] = $row;
			}
			$result->closeCursor();
		}

		if ($rows === []) {
			return [];
		}
		$ids = array_keys($rows);
		$counts = $this->visibleCounts($userId, $ids);
		$out = [];
		foreach ($rows as $id => $row) {
			$role = $this->access->effectiveRole($userId, $row);
			if ($role === 'none') {
				continue;
			}
			$out[] = $this->serialize($row, $role, $counts[$id] ?? 0);
		}
		usort($out, static fn(array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']));
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get(string $userId, int $collectionId): array
	{
		$collection = $this->access->requireCollection($userId, $collectionId);
		$role = (string)$collection['effectiveRole'];
		$items = $this->visibleItems($userId, $collectionId);
		$data = $this->serialize($collection, $role, count($items));
		$data['items'] = $items;
		// Total anchors vs visible ones: the companion says "18 of 20" without
		// ever seeing a foreign title.
		$data['anchorCount'] = $this->countAnchors($collectionId);
		$data['grants'] = $role === CollectionRoleCatalog::OWNER ? $this->listGrants($collectionId) : [];
		$data['canShare'] = $this->access->canShare($userId);
		$data['sharingEnabled'] = $this->access->sharingEnabled();
		return $data;
	}

	private function countAnchors(int $collectionId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** @return array<string,mixed> */
	public function create(string $userId, string $name, ?string $description = null): array
	{
		$name = $this->validName($name);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::COLLECTIONS)->values([
			'owner_user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($name),
			'description' => $qb->createNamedParameter($this->validDescription($description)),
			'visibility' => $qb->createNamedParameter('private'),
			'is_public' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'collection.created', 'collection', (string)$id, ['name' => $name]);
		return $this->get($userId, $id);
	}

	/**
	 * @param array{name?:string,description?:string|null,visibility?:string} $fields
	 * @return array<string,mixed>
	 */
	public function update(string $userId, int $collectionId, array $fields): array
	{
		$collection = $this->access->requireRole($userId, $collectionId, CollectionRoleCatalog::EDIT_ROLES);
		$role = (string)$collection['effectiveRole'];
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::COLLECTIONS);
		$changed = [];
		if (array_key_exists('name', $fields)) {
			$qb->set('name', $qb->createNamedParameter($this->validName((string)$fields['name'])));
			$changed[] = 'name';
		}
		if (array_key_exists('description', $fields)) {
			$qb->set('description', $qb->createNamedParameter($this->validDescription($fields['description'])));
			$changed[] = 'description';
		}
		if (array_key_exists('syncKobo', $fields)) {
			if ($role !== CollectionRoleCatalog::OWNER) {
				throw new \OCA\BookCheck\Exception\ForbiddenException('Only the owner can change Kobo sync for a collection.');
			}
			$qb->set('sync_kobo', $qb->createNamedParameter($fields['syncKobo'] ? 1 : 0, IQueryBuilder::PARAM_INT));
			$changed[] = 'syncKobo';
		}
		if (array_key_exists('visibility', $fields)) {
			if ($role !== CollectionRoleCatalog::OWNER) {
				throw new \OCA\BookCheck\Exception\ForbiddenException('Only the owner can change who a collection is shared with.');
			}
			$visibility = (string)$fields['visibility'];
			if (!in_array($visibility, ['private', 'shared'], true)) {
				throw new ValidationException('Choose private or shared.', ['visibility' => 'invalid']);
			}
			if ($visibility === 'shared' && !$this->access->canShare($userId)) {
				throw new ValidationException('Sharing collections is not enabled for your account.', ['visibility' => 'forbidden']);
			}
			$qb->set('visibility', $qb->createNamedParameter($visibility));
			$changed[] = 'visibility';
		}
		if ($changed === []) {
			return $this->get($userId, $collectionId);
		}
		$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->audit->log($userId, 'collection.updated', 'collection', (string)$collectionId, ['fields' => $changed]);
		return $this->get($userId, $collectionId);
	}

	public function delete(string $userId, int $collectionId): void
	{
		$this->access->requireRole($userId, $collectionId, [CollectionRoleCatalog::OWNER]);
		$this->db->beginTransaction();
		try {
			foreach ([Schema::COLLECTION_ITEMS, Schema::COLLECTION_GRANTS] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)
					->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::COLLECTIONS)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'collection.deleted', 'collection', (string)$collectionId, []);
	}

	/**
	 * Add a book file anchor. The caller must currently be able to access the
	 * file; the collection role never substitutes for Files access.
	 */
	public function addItem(string $userId, int $collectionId, int $fileId): array
	{
		$this->access->requireRole($userId, $collectionId, CollectionRoleCatalog::EDIT_ROLES);
		if ($fileId < 1) {
			throw new ValidationException('Choose a book.', ['fileId' => 'invalid']);
		}
		$book = $this->books->findByFileId($userId, $fileId);
		if ($book === null) {
			// No access to the file (or not indexed): same answer as a missing file.
			throw new NotFoundException();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('position'))->from(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$max = $result->fetchOne();
		$result->closeCursor();
		$position = ((int)$max) + 1;
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::COLLECTION_ITEMS)->values([
				'collection_id' => $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT),
				'book_id' => $qb->createNamedParameter((int)$book['id'], IQueryBuilder::PARAM_INT),
				'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'fingerprint' => $qb->createNamedParameter($book['etag'] !== null ? mb_substr((string)$book['etag'], 0, 64) : null),
				'added_by' => $qb->createNamedParameter($userId),
				'position' => $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT),
				'added_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			// Idempotent add: already a member.
		}
		$this->audit->log($userId, 'collection.item_added', 'collection', (string)$collectionId, ['fileId' => $fileId]);
		$this->touch($collectionId);
		return $this->get($userId, $collectionId);
	}

	public function removeItem(string $userId, int $collectionId, int $fileId): array
	{
		$this->access->requireRole($userId, $collectionId, CollectionRoleCatalog::EDIT_ROLES);
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::COLLECTION_ITEMS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->audit->log($userId, 'collection.item_removed', 'collection', (string)$collectionId, ['fileId' => $fileId]);
		$this->touch($collectionId);
		return $this->get($userId, $collectionId);
	}

	/**
	 * @param list<int> $fileIds ordered anchor list
	 */
	public function reorder(string $userId, int $collectionId, array $fileIds): array
	{
		$this->access->requireRole($userId, $collectionId, CollectionRoleCatalog::EDIT_ROLES);
		$position = 0;
		foreach ($fileIds as $fileId) {
			$fileId = (int)$fileId;
			if ($fileId < 1) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::COLLECTION_ITEMS)
				->set('position', $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			$position++;
		}
		$this->touch($collectionId);
		return $this->get($userId, $collectionId);
	}

	/** @return list<array<string,mixed>> */
	public function listGrants(int $collectionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => [
			'id' => (int)$row['id'],
			'principalType' => (string)$row['principal_type'],
			'principalId' => (string)$row['principal_id'],
			'role' => (string)$row['role'],
			'grantedBy' => $row['granted_by'] !== null ? (string)$row['granted_by'] : null,
			'createdAt' => (int)$row['created_at'],
		], $rows);
	}

	public function addGrant(string $userId, int $collectionId, string $principalType, string $principalId, string $role): array
	{
		$collection = $this->access->requireRole($userId, $collectionId, [CollectionRoleCatalog::OWNER]);
		if (!$this->access->sharingEnabled()) {
			throw new ValidationException('Collection sharing is turned off on this server.', ['sharing' => 'disabled']);
		}
		if (!$this->access->canShare($userId)) {
			throw new ValidationException('Sharing collections is not enabled for your account.', ['sharing' => 'forbidden']);
		}
		if (!CollectionRoleCatalog::isGrantable($role)) {
			throw new ValidationException('Choose a valid role.', ['role' => 'invalid']);
		}
		try {
			$principal = $this->access->resolvePrincipal($principalType, $principalId);
		} catch (\InvalidArgumentException $e) {
			$field = $e->getMessage() === 'circles_unavailable' ? 'circles_unavailable' : 'principal';
			throw new ValidationException('That person or group was not found.', [$field => 'invalid']);
		}
		if ($principal['type'] === CollectionRoleCatalog::PRINCIPAL_USER && $principal['id'] === $userId) {
			throw new ValidationException('You already own this collection.', ['principal' => 'self']);
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::COLLECTION_GRANTS)->values([
				'collection_id' => $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT),
				'principal_type' => $qb->createNamedParameter($principal['type']),
				'principal_id' => $qb->createNamedParameter($principal['id']),
				'role' => $qb->createNamedParameter($role),
				'granted_by' => $qb->createNamedParameter($userId),
				'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException('That person or group already has access.', ['principal' => 'exists']);
		}
		$this->audit->log($userId, 'collection.grant_added', 'collection', (string)$collectionId, [
			'principalType' => $principal['type'],
			'principalId' => $principal['id'],
			'role' => $role,
		]);
		$this->touch($collectionId);
		return $this->get($userId, (int)$collection['id']);
	}

	public function revokeGrant(string $userId, int $collectionId, int $grantId): array
	{
		$this->access->requireRole($userId, $collectionId, [CollectionRoleCatalog::OWNER]);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($grantId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$grant = $result->fetch();
		$result->closeCursor();
		if ($grant === false) {
			throw new NotFoundException();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($grantId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->audit->log($userId, 'collection.grant_revoked', 'collection', (string)$collectionId, [
			'principalType' => (string)$grant['principal_type'],
			'principalId' => (string)$grant['principal_id'],
		]);
		$this->touch($collectionId);
		return $this->get($userId, $collectionId);
	}

	public function transferOwnership(string $userId, int $collectionId, string $targetUserId): array
	{
		$collection = $this->access->requireRole($userId, $collectionId, [CollectionRoleCatalog::OWNER]);
		$target = $this->access->resolvePrincipal(CollectionRoleCatalog::PRINCIPAL_USER, $targetUserId);
		if (!$this->accessControl->canUseApp($target['id'])) {
			throw new ValidationException('That person cannot use BookCheck.', ['target' => 'no_access']);
		}
		if ($target['id'] === $userId) {
			throw new ValidationException('You already own this collection.', ['target' => 'self']);
		}
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::COLLECTIONS)
				->set('owner_user_id', $qb->createNamedParameter($target['id']))
				->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			// The old owner keeps a curator grant so they can still contribute.
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::COLLECTION_GRANTS)
				->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER)))
				->andWhere($qb->expr()->eq('principal_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::COLLECTION_GRANTS)->values([
				'collection_id' => $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT),
				'principal_type' => $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER),
				'principal_id' => $qb->createNamedParameter($userId),
				'role' => $qb->createNamedParameter(CollectionRoleCatalog::CURATOR),
				'granted_by' => $qb->createNamedParameter($target['id']),
				'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'collection.transferred', 'collection', (string)$collectionId, [
			'from' => $userId,
			'to' => $target['id'],
		]);
		return $this->get($target['id'], $collectionId);
	}

	/** A direct user grantee may remove their own grant. Owners must transfer or delete. */
	public function leave(string $userId, int $collectionId): void
	{
		$collection = $this->access->requireCollection($userId, $collectionId);
		if ((string)$collection['effectiveRole'] === CollectionRoleCatalog::OWNER) {
			throw new ValidationException('Transfer the collection or delete it instead of leaving.', ['collection' => 'owner']);
		}
		$qb = $this->db->getQueryBuilder();
		$deleted = $qb->delete(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER)))
			->andWhere($qb->expr()->eq('principal_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		if ($deleted === 0) {
			throw new ValidationException('Your access comes from a group or circle; ask the owner to remove it.', ['collection' => 'group_grant']);
		}
		$this->audit->log($userId, 'collection.left', 'collection', (string)$collectionId, []);
		$this->touch($collectionId);
	}

	/** Grant/item changes are collection changes: bump the sync watermark. */
	private function touch(int $collectionId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::COLLECTIONS)
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Per-viewer item list. An inaccessible anchor contributes nothing: no
	 * title, cover, link, count or search hit.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function visibleItems(string $userId, int $collectionId, int $limit = 500): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.file_id', 'i.position', 'b.id AS book_id', 'b.title', 'b.authors_json', 'b.format', 'b.status')
			->from(Schema::COLLECTION_ITEMS, 'i')
			->innerJoin('i', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('b.file_id', 'i.file_id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
			))
			->where($qb->expr()->eq('i.collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->orderBy('i.position', 'ASC')
			->addOrderBy('i.id', 'ASC')
			->setMaxResults(max(1, min(500, $limit)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$authors = json_decode((string)($row['authors_json'] ?? '[]'), true);
			$out[] = [
				'fileId' => (int)$row['file_id'],
				'bookId' => (int)$row['book_id'],
				'position' => (int)$row['position'],
				'title' => (string)$row['title'],
				'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
				'format' => (string)$row['format'],
				'status' => (string)$row['status'],
			];
		}
		return $out;
	}

	/**
	 * Visible counts for many collections in one query (NFR-31).
	 *
	 * @param list<int> $collectionIds
	 * @return array<int,int>
	 */
	private function visibleCounts(string $userId, array $collectionIds): array
	{
		if ($collectionIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.collection_id')->selectAlias($qb->func()->count('i.id'), 'visible_count')
			->from(Schema::COLLECTION_ITEMS, 'i')
			->innerJoin('i', Schema::USER_BOOKS, 'b', $qb->expr()->andX(
				$qb->expr()->eq('b.file_id', 'i.file_id'),
				$qb->expr()->eq('b.user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('b.hidden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
			))
			->where($qb->expr()->in('i.collection_id', $qb->createNamedParameter($collectionIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('i.collection_id');
		$result = $qb->executeQuery();
		$out = [];
		foreach ($result->fetchAll() as $row) {
			$out[(int)$row['collection_id']] = (int)$row['visible_count'];
		}
		$result->closeCursor();
		return $out;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function serialize(array $row, string $role, int $visibleCount): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'description' => $row['description'] ?? null,
			'ownerId' => (string)$row['owner_user_id'],
			'visibility' => (string)($row['visibility'] ?? 'private'),
			'syncKobo' => (int)($row['sync_kobo'] ?? 0) === 1,
			'role' => $role,
			'visibleItemCount' => $visibleCount,
			'canEdit' => in_array($role, CollectionRoleCatalog::EDIT_ROLES, true),
			'canManageGrants' => $role === CollectionRoleCatalog::OWNER,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	private function validName(string $name): string
	{
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give the collection a name (up to 255 characters).', ['name' => 'invalid']);
		}
		return $name;
	}

	private function validDescription(?string $description): ?string
	{
		if ($description === null) {
			return null;
		}
		$description = trim($description);
		if ($description === '') {
			return null;
		}
		if (mb_strlen($description) > 2000) {
			throw new ValidationException('The description is too long.', ['description' => 'too_long']);
		}
		return $description;
	}
}
