<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\MailTemplateRenderer;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * FM-15: email templates. Built-in templates are read-only system rows;
 * users can add their own. Variable rendering lives in MailTemplateRenderer.
 */
class MailTemplateService
{
	public const SYSTEM_DEFAULT_NAME = 'Default';
	public const SYSTEM_DEFAULT_SUBJECT = 'Your book: {{title}}';
	public const SYSTEM_DEFAULT_BODY = "Hello,\n\n{{title}} by {{authors}} is attached.\n\nSent from BookCheck.";

	public function __construct(
		private IDBConnection $db,
		private AuditService $audit,
	) {
	}

	/** @return list<array<string,mixed>> system + own templates */
	public function listTemplates(string $userId): array
	{
		$this->ensureSystem();
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_TEMPLATES)
			->where($qb->expr()->eq('is_system', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('is_system', 'DESC')->addOrderBy('name', 'ASC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalize($row), $rows);
	}

	/** @return array<string,mixed> */
	public function getTemplate(string $userId, int $id): array
	{
		return $this->normalize($this->templateRow($userId, $id));
	}

	public function systemDefaultId(): int
	{
		$this->ensureSystem();
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::MAIL_TEMPLATES)
			->where($qb->expr()->eq('is_system', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('name', $qb->createNamedParameter(self::SYSTEM_DEFAULT_NAME)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		if ($id === false) {
			throw new NotFoundException();
		}
		return (int)$id;
	}

	/**
	 * Resolution order: dialog choice → recipient template → user default →
	 * system default.
	 */
	public function resolve(string $userId, ?int $dialogTemplateId, ?int $recipientTemplateId, ?int $userDefaultTemplateId): array
	{
		foreach ([$dialogTemplateId, $recipientTemplateId, $userDefaultTemplateId] as $candidate) {
			if ($candidate !== null && $candidate > 0) {
				try {
					return $this->getTemplate($userId, $candidate);
				} catch (NotFoundException) {
					// fall through to the next source
				}
			}
		}
		return $this->getTemplate($userId, $this->systemDefaultId());
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function createTemplate(string $userId, array $fields): array
	{
		$data = $this->validate($fields);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::MAIL_TEMPLATES)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'name' => $qb->createNamedParameter($data['name']),
			'subject' => $qb->createNamedParameter($data['subject']),
			'body' => $qb->createNamedParameter($data['body']),
			'is_system' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'email.template_created', 'mail_template', (string)$id, []);
		return $this->getTemplate($userId, $id);
	}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	public function updateTemplate(string $userId, int $id, array $fields): array
	{
		$current = $this->templateRow($userId, $id);
		if ((int)$current['is_system'] === 1) {
			throw new ValidationException('Built-in templates cannot be edited.', ['template' => 'system']);
		}
		$data = $this->validate(array_merge([
			'name' => $current['name'], 'subject' => $current['subject'], 'body' => $current['body'],
		], $fields));
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::MAIL_TEMPLATES)
			->set('name', $qb->createNamedParameter($data['name']))
			->set('subject', $qb->createNamedParameter($data['subject']))
			->set('body', $qb->createNamedParameter($data['body']))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.template_updated', 'mail_template', (string)$id, []);
		return $this->getTemplate($userId, $id);
	}

	public function deleteTemplate(string $userId, int $id): void
	{
		$current = $this->templateRow($userId, $id);
		if ((int)$current['is_system'] === 1) {
			throw new ValidationException('Built-in templates cannot be deleted.', ['template' => 'system']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::MAIL_TEMPLATES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'email.template_deleted', 'mail_template', (string)$id, []);
	}

	private function ensureSystem(): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::MAIL_TEMPLATES)
			->where($qb->expr()->eq('is_system', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('name', $qb->createNamedParameter(self::SYSTEM_DEFAULT_NAME)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$exists = $result->fetchOne();
		$result->closeCursor();
		if ($exists !== false) {
			return;
		}
		$now = time();
		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert(Schema::MAIL_TEMPLATES)->values([
				'user_id' => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
				'name' => $qb->createNamedParameter(self::SYSTEM_DEFAULT_NAME),
				'subject' => $qb->createNamedParameter(self::SYSTEM_DEFAULT_SUBJECT),
				'body' => $qb->createNamedParameter(self::SYSTEM_DEFAULT_BODY),
				'is_system' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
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
	 * @param array<string,mixed> $fields
	 * @return array{name:string,subject:string,body:string}
	 */
	private function validate(array $fields): array
	{
		$name = trim((string)($fields['name'] ?? ''));
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ValidationException('Give this template a name.', ['name' => 'required']);
		}
		$subject = MailTemplateRenderer::subject((string)($fields['subject'] ?? ''), []);
		if ($subject === '') {
			throw new ValidationException('Add a subject.', ['subject' => 'required']);
		}
		$body = trim((string)($fields['body'] ?? ''));
		if ($body === '') {
			throw new ValidationException('Add a message.', ['body' => 'required']);
		}
		return ['name' => $name, 'subject' => mb_substr((string)($fields['subject'] ?? ''), 0, 255), 'body' => mb_substr($body, 0, 20000)];
	}

	/** @return array<string,mixed> */
	private function templateRow(string $userId, int $id): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::MAIL_TEMPLATES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('is_system', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
			));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $row;
	}

	/** @return array<string,mixed> */
	private function normalize(array $row): array
	{
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'subject' => (string)$row['subject'],
			'body' => (string)($row['body'] ?? ''),
			'isSystem' => (int)$row['is_system'] === 1,
			'variables' => MailTemplateRenderer::VARIABLES,
			'createdAt' => (int)$row['created_at'],
			'updatedAt' => (int)$row['updated_at'],
		];
	}
}
