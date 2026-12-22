<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-12/INV-3: Kobo device tokens.
 *
 * A token is a bearer-like password: >=256 bits of entropy, returned exactly
 * once, stored only as sha256. Revocation is immediate because every request
 * resolves the hash and requires `revoked_at IS NULL`.
 */
class KoboTokenService
{
	public const TOKEN_PREFIX = 'bkc_kobo_';

	public function __construct(
		private IDBConnection $db,
		private AuditService $audit,
	) {
	}

	/** @return array{device:array<string,mixed>,token:string} */
	public function createDevice(string $userId, string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			$name = 'Kobo';
		}
		$name = mb_substr($name, 0, 255);
		$token = self::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::KOBO_DEVICES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($name),
			'token_hash' => $qb->createNamedParameter(hash('sha256', $token)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'kobo.device_created', 'kobo_device', (string)$id, ['name' => $name]);
		return ['device' => $this->serialize($this->rowById($userId, $id)), 'token' => $token];
	}

	/** @return list<array<string,mixed>> */
	public function listDevices(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOBO_DEVICES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->serialize($row), $rows);
	}

	/** @return array<string,mixed> */
	public function renameDevice(string $userId, int $deviceId, string $name): array
	{
		$name = trim($name);
		if ($name === '') {
			throw new ValidationException('A device name is required.', ['name' => 'required']);
		}
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::KOBO_DEVICES)
			->set('name', $qb->createNamedParameter(mb_substr($name, 0, 255)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		if ($updated === 0) {
			throw new NotFoundException();
		}
		$this->audit->log($userId, 'kobo.device_renamed', 'kobo_device', (string)$deviceId, []);
		return $this->serialize($this->rowById($userId, $deviceId));
	}

	public function revokeDevice(string $userId, int $deviceId): void
	{
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::KOBO_DEVICES)
			->set('revoked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->isNull('revoked_at'))
			->executeStatement();
		if ($updated === 0) {
			throw new NotFoundException();
		}
		$this->audit->log($userId, 'kobo.device_revoked', 'kobo_device', (string)$deviceId, []);
	}

	/**
	 * Resolve a bearer token to its device. Returns null for malformed,
	 * unknown and revoked tokens alike (uniform 404 at the controller).
	 *
	 * @return array<string,mixed>|null
	 */
	public function resolveToken(string $token): ?array
	{
		if (!str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) < 40 || strlen($token) > 128) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOBO_DEVICES)
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter(hash('sha256', $token))))
			->andWhere($qb->expr()->isNull('revoked_at'));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	public function touch(int $deviceId, bool $synced = false): void
	{
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::KOBO_DEVICES)
			->set('last_seen_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
		if ($synced) {
			$qb->set('last_sync_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteAllForUser(string $userId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::KOBO_DEVICES)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function serialize(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'createdAt' => (int)$row['created_at'],
			'lastSeenAt' => $row['last_seen_at'] !== null ? (int)$row['last_seen_at'] : null,
			'lastSyncAt' => $row['last_sync_at'] !== null ? (int)$row['last_sync_at'] : null,
			'revoked' => $row['revoked_at'] !== null,
			'revokedAt' => $row['revoked_at'] !== null ? (int)$row['revoked_at'] : null,
		];
	}

	/** @return array<string,mixed> */
	private function rowById(string $userId, int $deviceId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::KOBO_DEVICES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($deviceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}
}
