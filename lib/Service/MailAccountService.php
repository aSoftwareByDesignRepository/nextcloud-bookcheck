<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Mail\IMailer;

/**
 * FM-15: email providers (from-identities; SMTP transport is the Nextcloud
 * server mailer per the spec's M0 transport choice) and recipients.
 *
 * Provider passwords are write-only: encrypted with SecretCipher, never
 * returned by any read path. Recipients are per-user and deduped by
 * (email, device type).
 */
class MailAccountService
{
	public const DEVICE_TYPES = ['kindle', 'generic'];
	public const SECURE_MODES = ['none', 'ssl', 'starttls'];
	/** Hard cap on group fan-out: one sendToGroup call mints this many mails at most. */
	public const MAX_GROUP_MEMBERS = 50;

	public function __construct(
		private IDBConnection $db,
		private SecretCipher $cipher,
		private IMailer $mailer,
		private AuditService $audit,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listProviders(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_PROVIDERS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalizeProvider($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getProvider(string $userId, int $id): array
	{
		return $this->normalizeProvider($this->providerRow($userId, $id));
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function createProvider(string $userId, array $fields): array
	{
		$data = $this->validateProvider($fields, true);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_PROVIDERS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($data['name']),
			'host' => $qb->createNamedParameter($data['host']),
			'port' => $qb->createNamedParameter($data['port'], IQueryBuilder::PARAM_INT),
			'secure' => $qb->createNamedParameter($data['secure']),
			'username' => $qb->createNamedParameter($data['username']),
			'password_encrypted' => $qb->createNamedParameter($data['password'] !== null ? $this->cipher->encrypt($data['password']) : null),
			'from_name' => $qb->createNamedParameter($data['fromName']),
			'from_address' => $qb->createNamedParameter($data['fromAddress']),
			'is_default' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException('You already have a mail identity with this name.', ['name' => 'exists']);
		}
		$id = (int)$qb->getLastInsertId();
		if (count($this->listProviders($userId)) === 1) {
			$this->setDefaultProvider($userId, $id);
		}
		$this->audit->log($userId, 'email.provider_created', 'mail_provider', (string)$id, []);
		return $this->getProvider($userId, $id);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateProvider(string $userId, int $id, array $fields): array
	{
		$current = $this->providerRow($userId, $id);
		$data = $this->validateProvider($fields, false, $current);
		$set = [];
		foreach (['name', 'host', 'secure', 'username', 'fromName', 'fromAddress'] as $key) {
			$column = $key === 'fromAddress' ? 'from_address' : ($key === 'fromName' ? 'from_name' : $key);
			$set[$column] = $data[$key];
		}
		$set['port'] = $data['port'];
		if ($data['password'] !== null) {
			$set['password_encrypted'] = $this->cipher->encrypt($data['password']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_PROVIDERS);
		foreach ($set as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.provider_updated', 'mail_provider', (string)$id, ['fields' => array_keys($fields)]);
		return $this->getProvider($userId, $id);
	}

	public function deleteProvider(string $userId, int $id): void
	{
		$this->providerRow($userId, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_PROVIDERS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.provider_deleted', 'mail_provider', (string)$id, []);
	}

	public function setDefaultProvider(string $userId, int $id): void
	{
		$this->providerRow($userId, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_PROVIDERS)->set('is_default', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_PROVIDERS)->set('is_default', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return array<string,mixed>|null */
	public function defaultProvider(string $userId): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_PROVIDERS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('is_default', 'DESC')->addOrderBy('id', 'ASC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->normalizeProvider($row);
	}

	/** Used only by the send path; never serialized. */
	public function providerPassword(string $userId, int $id): ?string
	{
		$row = $this->providerRow($userId, $id);
		if ($row['password_encrypted'] === null || $row['password_encrypted'] === '') {
			return null;
		}
		return $this->cipher->decrypt((string)$row['password_encrypted']);
	}

	/* ---------------------------------- recipients ---------------------------------- */

	/** @return list<array<string,mixed>> */
	public function listRecipients(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_RECIPIENTS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalizeRecipient($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getRecipient(string $userId, int $id): array
	{
		return $this->normalizeRecipient($this->recipientRow($userId, $id));
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function createRecipient(string $userId, array $fields): array
	{
		$data = $this->validateRecipient($fields, true);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_RECIPIENTS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($data['name']),
			'email' => $qb->createNamedParameter($data['email']),
			'device_type' => $qb->createNamedParameter($data['deviceType']),
			'preferred_format' => $qb->createNamedParameter($data['preferredFormat']),
			'template_id' => $qb->createNamedParameter($data['templateId'], IQueryBuilder::PARAM_INT),
			'is_default' => $qb->createNamedParameter($data['isDefault'] ? 1 : 0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
				throw $e;
			}
			throw new ValidationException('This address is already in your recipients.', ['email' => 'exists']);
		}
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'email.recipient_created', 'mail_recipient', (string)$id, ['deviceType' => $data['deviceType']]);
		return $this->getRecipient($userId, $id);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateRecipient(string $userId, int $id, array $fields): array
	{
		$current = $this->recipientRow($userId, $id);
		$data = $this->validateRecipient($fields, false, $current);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_RECIPIENTS)
			->set('name', $qb->createNamedParameter($data['name']))
			->set('email', $qb->createNamedParameter($data['email']))
			->set('device_type', $qb->createNamedParameter($data['deviceType']))
			->set('preferred_format', $qb->createNamedParameter($data['preferredFormat']))
			->set('template_id', $qb->createNamedParameter($data['templateId'], IQueryBuilder::PARAM_INT))
			->set('is_default', $qb->createNamedParameter($data['isDefault'] ? 1 : 0, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.recipient_updated', 'mail_recipient', (string)$id, []);
		return $this->getRecipient($userId, $id);
	}

	public function deleteRecipient(string $userId, int $id): void
	{
		$this->recipientRow($userId, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_RECIPIENTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.recipient_deleted', 'mail_recipient', (string)$id, []);
	}

	/* ---------------------------------- groups ---------------------------------- */

	/** @return list<array<string,mixed>> */
	public function listGroups(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_GROUPS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $row) {
			$out[] = $this->normalizeGroup($userId, $row);
		}
		return $out;
	}

	/**
	 * @param list<int> $recipientIds
	 * @return array<string,mixed>
	 */
	public function createGroup(string $userId, string $name, array $recipientIds = []): array
	{
		$name = $this->validGroupName($name);
		$members = $this->validMembers($userId, $recipientIds);
		$now = time();
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::MAIL_GROUPS)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'name' => $qb->createNamedParameter($name),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			try {
				$qb->executeStatement();
			} catch (\OCP\DB\Exception $e) {
				if (!\OCA\BookCheck\Util\DbError::isUniqueConstraint($e)) {
					throw $e;
				}
				throw new ValidationException('You already have a group with this name.', ['name' => 'exists']);
			}
			$id = (int)$qb->getLastInsertId();
			$this->setGroupMembers($id, $members);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'email.group_created', 'mail_group', (string)$id, ['members' => count($members)]);
		return $this->getGroup($userId, $id);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateGroup(string $userId, int $id, array $fields): array
	{
		$current = $this->groupRow($userId, $id);
		$name = array_key_exists('name', $fields) ? $this->validGroupName((string)$fields['name']) : (string)$current['name'];
		$members = array_key_exists('recipientIds', $fields) && is_array($fields['recipientIds'])
			? $this->validMembers($userId, $fields['recipientIds'])
			: null;
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->update(Schema::MAIL_GROUPS)
				->set('name', $qb->createNamedParameter($name))
				->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			if ($members !== null) {
				$this->setGroupMembers($id, $members);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'email.group_updated', 'mail_group', (string)$id, []);
		return $this->getGroup($userId, $id);
	}

	public function deleteGroup(string $userId, int $id): void
	{
		$this->groupRow($userId, $id);
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::MAIL_GROUP_MEMBERS)
				->where($qb->expr()->eq('group_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete(Schema::MAIL_GROUPS)
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($userId, 'email.group_deleted', 'mail_group', (string)$id, []);
	}

	/** @return array<string,mixed> */
	public function getGroup(string $userId, int $id): array
	{
		return $this->normalizeGroup($userId, $this->groupRow($userId, $id));
	}

	/**
	 * All recipients of a group, deduped by address+device.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function groupRecipients(string $userId, int $groupId): array
	{
		$this->groupRow($userId, $groupId);
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.recipient_id')->from(Schema::MAIL_GROUP_MEMBERS, 'm')
			->where($qb->expr()->eq('m.group_id', $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map(static fn(array $r): int => (int)$r['recipient_id'], $result->fetchAll());
		$result->closeCursor();
		$out = [];
		foreach ($ids as $recipientId) {
			try {
				$out[] = $this->getRecipient($userId, $recipientId);
			} catch (NotFoundException) {
				// revoked recipient: skip, never leak
			}
		}
		return $out;
	}

	/** @param list<int> $recipientIds */
	private function setGroupMembers(int $groupId, array $recipientIds): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_GROUP_MEMBERS)
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		foreach ($recipientIds as $recipientId) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::MAIL_GROUP_MEMBERS)->values([
				'group_id' => $qb->createNamedParameter($groupId, IQueryBuilder::PARAM_INT),
				'recipient_id' => $qb->createNamedParameter($recipientId, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		}
	}

	private function validGroupName(string $name): string
	{
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give this group a name.', ['name' => 'required']);
		}
		return $name;
	}

	/**
	 * @param list<mixed> $recipientIds
	 * @return list<int>
	 */
	private function validMembers(string $userId, array $recipientIds): array
	{
		// Fan-out bound: one sendToGroup call mints count(members) outbound mails
		// — membership must have a hard size or the per-call throttle means nothing.
		if (count($recipientIds) > self::MAX_GROUP_MEMBERS) {
			throw new ValidationException('A group can hold at most ' . self::MAX_GROUP_MEMBERS . ' recipients.', ['recipientIds' => 'too_many']);
		}
		$out = [];
		foreach ($recipientIds as $recipientId) {
			if (!is_numeric($recipientId)) {
				throw new ValidationException('Choose recipients from your list.', ['recipientIds' => 'invalid']);
			}
			$this->recipientRow($userId, (int)$recipientId);
			$out[] = (int)$recipientId;
		}
		return array_values(array_unique($out));
	}

	/** @return array<string,mixed> */
	private function groupRow(string $userId, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_GROUPS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function normalizeGroup(string $userId, array $row): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('recipient_id')->from(Schema::MAIL_GROUP_MEMBERS)
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$ids = array_map(static fn(array $r): int => (int)$r['recipient_id'], $result->fetchAll());
		$result->closeCursor();
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'recipientIds' => $ids,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	/* ---------------------------------- preferences ---------------------------------- */

	/** @return array{defaultRecipientId:?int,defaultTemplateId:?int} */
	public function getPreferences(string $userId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_PREFS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return [
			'defaultRecipientId' => $row !== false && $row['default_recipient_id'] !== null ? (int)$row['default_recipient_id'] : null,
			'defaultTemplateId' => $row !== false && $row['default_template_id'] !== null ? (int)$row['default_template_id'] : null,
		];
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array{defaultRecipientId:?int,defaultTemplateId:?int}
	 */
	public function savePreferences(string $userId, array $fields): array
	{
		$current = $this->getPreferences($userId);
		$recipientId = array_key_exists('defaultRecipientId', $fields) ? $this->intOrNull($fields['defaultRecipientId']) : $current['defaultRecipientId'];
		$templateId = array_key_exists('defaultTemplateId', $fields) ? $this->intOrNull($fields['defaultTemplateId']) : $current['defaultTemplateId'];
		if ($recipientId !== null) {
			$this->recipientRow($userId, $recipientId);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_PREFS)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_PREFS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'default_recipient_id' => $qb->createNamedParameter($recipientId, IQueryBuilder::PARAM_INT),
			'default_template_id' => $qb->createNamedParameter($templateId, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $this->getPreferences($userId);
	}

	private function intOrNull(mixed $value): ?int
	{
		if ($value === null || $value === '' || !is_numeric($value)) {
			return null;
		}
		$int = (int)$value;
		return $int > 0 ? $int : null;
	}

	/* ---------------------------------- validation ---------------------------------- */

	/**
	 * @param array<string,mixed> $fields
	 * @param array<string,mixed>|null $current
	 * @return array{name:string,host:string,port:int,secure:string,username:?string,password:?string,fromName:?string,fromAddress:string}
	 */
	private function validateProvider(array $fields, bool $creating, ?array $current = null): array
	{
		$name = trim((string)($fields['name'] ?? ($current['name'] ?? '')));
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give this mail identity a name.', ['name' => 'required']);
		}
		$host = trim((string)($fields['host'] ?? ($current['host'] ?? '')));
		if ($host === '' || mb_strlen($host) > 255 || preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host) !== 1) {
			throw new ValidationException('Enter the SMTP server host name.', ['host' => 'invalid']);
		}
		$port = (int)($fields['port'] ?? ($current['port'] ?? 587));
		if ($port < 1 || $port > 65535) {
			throw new ValidationException('Enter a valid port.', ['port' => 'invalid']);
		}
		$secure = strtolower(trim((string)($fields['secure'] ?? ($current['secure'] ?? 'starttls'))));
		if (!in_array($secure, self::SECURE_MODES, true)) {
			throw new ValidationException('Choose a connection security mode.', ['secure' => 'invalid']);
		}
		$fromAddress = trim((string)($fields['fromAddress'] ?? ($current['from_address'] ?? '')));
		if ($fromAddress === '' || !$this->mailer->validateMailAddress($fromAddress)) {
			throw new ValidationException('Enter a valid sender address.', ['fromAddress' => 'invalid']);
		}
		$fromName = trim((string)($fields['fromName'] ?? ($current['from_name'] ?? '')));
		$username = trim((string)($fields['username'] ?? ($current['username'] ?? '')));
		$password = $fields['password'] ?? null;
		$password = is_string($password) && $password !== '' ? $password : null;
		return [
			'name' => $name,
			'host' => $host,
			'port' => $port,
			'secure' => $secure,
			'username' => $username !== '' ? mb_substr($username, 0, 255) : null,
			'password' => $password,
			'fromName' => $fromName !== '' ? mb_substr($fromName, 0, 255) : null,
			'fromAddress' => $fromAddress,
		];
	}

	/**
	 * @param array<string,mixed> $fields
	 * @param array<string,mixed>|null $current
	 * @return array{name:string,email:string,deviceType:string,preferredFormat:?string,isDefault:bool}
	 */
	private function validateRecipient(array $fields, bool $creating, ?array $current = null): array
	{
		$name = trim((string)($fields['name'] ?? ($current['name'] ?? '')));
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give this recipient a name.', ['name' => 'required']);
		}
		$email = strtolower(trim((string)($fields['email'] ?? ($current['email'] ?? ''))));
		if ($email === '' || !$this->mailer->validateMailAddress($email)) {
			throw new ValidationException('Enter a valid email address.', ['email' => 'invalid']);
		}
		$deviceType = strtolower(trim((string)($fields['deviceType'] ?? ($current['device_type'] ?? 'generic'))));
		if (!in_array($deviceType, self::DEVICE_TYPES, true)) {
			throw new ValidationException('Choose a recipient type.', ['deviceType' => 'invalid']);
		}
		$preferred = trim((string)($fields['preferredFormat'] ?? ($current['preferred_format'] ?? '')));
		$preferred = $preferred !== '' ? strtolower(mb_substr($preferred, 0, 16)) : null;
		$isDefault = array_key_exists('isDefault', $fields) ? (bool)$fields['isDefault'] : (bool)($current['is_default'] ?? false);
		$templateId = array_key_exists('templateId', $fields) ? $this->intOrNull($fields['templateId']) : (isset($current['template_id']) ? $this->intOrNull($current['template_id']) : null);
		return ['name' => $name, 'email' => $email, 'deviceType' => $deviceType, 'preferredFormat' => $preferred, 'templateId' => $templateId, 'isDefault' => $isDefault];
	}

	/** @return array<string,mixed> */
	private function providerRow(string $userId, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_PROVIDERS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function recipientRow(string $userId, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_RECIPIENTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function normalizeProvider(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'host' => (string)$row['host'],
			'port' => (int)$row['port'],
			'secure' => (string)$row['secure'],
			'username' => $row['username'] !== null ? (string)$row['username'] : null,
			'hasPassword' => $row['password_encrypted'] !== null && $row['password_encrypted'] !== '',
			'fromName' => $row['from_name'] !== null ? (string)$row['from_name'] : null,
			'fromAddress' => (string)$row['from_address'],
			'isDefault' => (int)$row['is_default'] === 1,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}

	/** @return array<string,mixed> */
	private function normalizeRecipient(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'email' => (string)$row['email'],
			'deviceType' => (string)$row['device_type'],
			'preferredFormat' => $row['preferred_format'] !== null ? (string)$row['preferred_format'] : null,
			'templateId' => isset($row['template_id']) && $row['template_id'] !== null ? (int)$row['template_id'] : null,
			'isDefault' => (int)$row['is_default'] === 1,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
