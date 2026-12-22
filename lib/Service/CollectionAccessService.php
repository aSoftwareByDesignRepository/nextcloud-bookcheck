<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * FM-27 / AC-27-1…9 / SEC-21/22/25: deny-by-default collection ACL resolved
 * live per request (owner → direct user grant → current group/circle
 * membership). No expanded member rows are cached, so revocation is
 * effective on the next request.
 *
 * Grants are shelf metadata only. They never create or widen Nextcloud Files
 * access; item visibility is separately intersected with the requester's own
 * accessible index.
 */
class CollectionAccessService
{
	public const CONFIG_SHARING_ENABLED = 'collection_sharing_enabled';
	private const USER_PREF_SHARE = 'share_collections';

	public function __construct(
		private IDBConnection $db,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private SettingsService $settings,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/** Global fail-closed toggle (default Off). */
	public function sharingEnabled(): bool
	{
		return $this->settings->getBool(self::CONFIG_SHARING_ENABLED, false);
	}

	/** Per-user permission, default on, restrictable. */
	public function canShare(string $userId): bool
	{
		return $this->config->getUserValue($userId, 'bookcheck', self::USER_PREF_SHARE, '1') === '1';
	}

	/**
	 * Circles are only offered when the Circles API is actually available;
	 * otherwise the grant type is unavailable with an explanation.
	 */
	public function circlesAvailable(): bool
	{
		return class_exists('\\OCA\\Circles\\CirclesManager');
	}

	/** @return list<string> */
	public function userGroupIds(string $userId): array
	{
		$user = $this->userManager->get($userId);
		return $user === null ? [] : $this->groupManager->getUserGroupIds($user);
	}

	/**
	 * Readable collections right now (owner or live grant), respecting the
	 * global sharing toggle. One place for the sync delta and any other
	 * consumer that needs the id/updated_at set without item resolution.
	 *
	 * @return array<int,array{id:int,name:string,owner:string,visibility:string,updatedAt:int,role:string}>
	 */
	public function readableCollections(string $userId): array
	{
		if ($userId === '' || $this->userManager->get($userId) === null) {
			return [];
		}
		$groups = $this->userGroupIds($userId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.id', 'c.name', 'c.owner_user_id', 'c.visibility', 'c.updated_at')
			->from(Schema::COLLECTIONS, 'c')
			->leftJoin('c', Schema::COLLECTION_GRANTS, 'g', $qb->expr()->eq('g.collection_id', 'c.id'));
		$orX = $qb->expr()->orX(
			$qb->expr()->eq('c.owner_user_id', $qb->createNamedParameter($userId)),
			$qb->expr()->andX(
				$qb->expr()->eq('g.principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER)),
				$qb->expr()->eq('g.principal_id', $qb->createNamedParameter($userId)),
			),
			$qb->expr()->eq('g.principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_CIRCLE)),
		);
		if ($groups !== []) {
			$orX->add($qb->expr()->andX(
				$qb->expr()->eq('g.principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_GROUP)),
				$qb->expr()->in('g.principal_id', $qb->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY)),
			));
		}
		$qb->where($orX)->orderBy('c.updated_at', 'ASC')->addOrderBy('c.id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			if (isset($out[$id])) {
				continue;
			}
			$role = $this->effectiveRole($userId, $row);
			if ($role === 'none') {
				continue;
			}
			if ($role !== CollectionRoleCatalog::OWNER && !$this->sharingEnabled()) {
				continue;
			}
			$out[$id] = [
				'id' => $id,
				'name' => (string)$row['name'],
				'owner' => (string)$row['owner_user_id'],
				'visibility' => (string)$row['visibility'],
				'updatedAt' => (int)$row['updated_at'],
				'role' => $role,
			];
		}
		return $out;
	}

	/**
	 * Resolve the caller's effective role for one collection row.
	 */
	public function effectiveRole(string $userId, array $collection): string	{
		if ($userId === '') {
			return 'none';
		}
		if ((string)($collection['owner_user_id'] ?? '') === $userId) {
			return CollectionRoleCatalog::OWNER;
		}
		$collectionId = (int)($collection['id'] ?? 0);
		if ($collectionId < 1) {
			return 'none';
		}

		$groups = $this->groupManager->getUserGroupIds($this->userManager->get($userId));

		$qb = $this->db->getQueryBuilder();
		$qb->select('principal_type', 'principal_id', 'role')
			->from(Schema::COLLECTION_GRANTS)
			->where($qb->expr()->eq('collection_id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->eq('principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_USER)),
					$qb->expr()->eq('principal_id', $qb->createNamedParameter($userId)),
				),
				$qb->expr()->eq('principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_GROUP)),
				$qb->expr()->eq('principal_type', $qb->createNamedParameter(CollectionRoleCatalog::PRINCIPAL_CIRCLE)),
			));
		$result = $qb->executeQuery();
		$grants = $result->fetchAll();
		$result->closeCursor();

		$best = 'none';
		foreach ($grants as $grant) {
			$type = (string)$grant['principal_type'];
			$principal = (string)$grant['principal_id'];
			$role = (string)$grant['role'];
			$applies = match ($type) {
				CollectionRoleCatalog::PRINCIPAL_USER => $principal === $userId,
				CollectionRoleCatalog::PRINCIPAL_GROUP => in_array($principal, $groups, true),
				CollectionRoleCatalog::PRINCIPAL_CIRCLE => $this->isCircleMember($userId, $principal),
				default => false,
			};
			if ($applies && CollectionRoleCatalog::rank($role) > CollectionRoleCatalog::rank($best)) {
				$best = $role;
			}
		}
		return $best;
	}

	/**
	 * Circle membership is only resolved when the Circles API is present;
	 * unavailable or failing probes resolve to "not a member" (fail closed).
	 */
	private function isCircleMember(string $userId, string $circleId): bool
	{
		if (!$this->circlesAvailable() || $circleId === '') {
			return false;
		}
		try {
			$manager = \OCP\Server::get('\\OCA\\Circles\\CirclesManager');
			if (!is_object($manager) || !method_exists($manager, 'getMembership')) {
				return false;
			}
			$membership = $manager->getMembership($userId, $circleId);
			return $membership !== null;
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck circle membership probe failed', ['errorClass' => $e::class]);
			return false;
		}
	}

	/**
	 * Load a collection the caller may at least read. No relationship (or a
	 * suspended non-owner grant while sharing is globally Off) is a uniform
	 * 404; the reason is never serialized.
	 *
	 * @return array<string,mixed> collection row + `effectiveRole`
	 * @throws NotFoundException
	 */
	public function requireCollection(string $userId, int $collectionId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::COLLECTIONS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$role = $this->effectiveRole($userId, $row);
		if ($role === 'none') {
			throw new NotFoundException();
		}
		if (!$this->sharingEnabled() && $role !== CollectionRoleCatalog::OWNER) {
			// Global toggle Off suspends non-owner access immediately.
			throw new NotFoundException();
		}
		$row['effectiveRole'] = $role;
		return $row;
	}

	/**
	 * Like requireCollection but enforces a minimum role set: a caller with a
	 * relationship but insufficient role gets 403 collection_forbidden.
	 *
	 * @param list<string> $allowedRoles
	 * @return array<string,mixed>
	 * @throws NotFoundException|ForbiddenException
	 */
	public function requireRole(string $userId, int $collectionId, array $allowedRoles): array
	{
		$collection = $this->requireCollection($userId, $collectionId);
		if (!in_array($collection['effectiveRole'], $allowedRoles, true)) {
			throw new ForbiddenException('Your role in this collection does not allow that action.');
		}
		return $collection;
	}

	/**
	 * Validate a grant principal against the Nextcloud directory
	 * (ghost UIDs/GIDs are rejected).
	 *
	 * @return array{type:string,id:string,label:string}
	 * @throws \InvalidArgumentException
	 */
	public function resolvePrincipal(string $type, string $id): array
	{
		$id = trim($id);
		if ($id === '') {
			throw new \InvalidArgumentException('principal');
		}
		switch ($type) {
			case CollectionRoleCatalog::PRINCIPAL_USER:
				$user = $this->userManager->get($id);
				if ($user === null || !$user->isEnabled()) {
					throw new \InvalidArgumentException('principal');
				}
				return ['type' => $type, 'id' => $id, 'label' => $user->getDisplayName() ?: $id];
			case CollectionRoleCatalog::PRINCIPAL_GROUP:
				$group = $this->groupManager->get($id);
				if ($group === null) {
					throw new \InvalidArgumentException('principal');
				}
				return ['type' => $type, 'id' => $id, 'label' => $group->getDisplayName() ?: $id];
			case CollectionRoleCatalog::PRINCIPAL_CIRCLE:
				if (!$this->circlesAvailable()) {
					throw new \InvalidArgumentException('circles_unavailable');
				}
				return ['type' => $type, 'id' => $id, 'label' => $id];
			default:
				throw new \InvalidArgumentException('principal_type');
		}
	}
}
