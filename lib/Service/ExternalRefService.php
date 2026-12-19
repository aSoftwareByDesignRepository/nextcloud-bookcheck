<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Util\ExternalRefSanitizer;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-28 / AC-28-3 / FC-0.3: cross-app reference snapshots.
 *
 * Stores only provenance + display snapshot for a sibling object; never
 * copies sibling business data. A reference is visible only to the user who
 * linked it, scoped to a book they own. `available` reflects a live O(1)
 * sibling probe so the UI can render a soft broken-link state.
 */
class ExternalRefService
{
	public function __construct(
		private IDBConnection $db,
		private BookService $books,
		private IAppManager $appManager,
		private ExternalRefSanitizer $sanitizer,
		private AuditService $audit,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForBook(string $userId, int $bookId): array
	{
		$this->books->getBook($userId, $bookId); // own accessible row only
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::EXTERNAL_REFS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('scope_type', $qb->createNamedParameter('book')))
			->andWhere($qb->expr()->eq('scope_id', $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(fn(array $row): array => $this->normalize($row, $userId), $rows);
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function addForBook(string $userId, int $bookId, array $input): array
	{
		$this->books->getBook($userId, $bookId);
		try {
			$clean = $this->sanitizer->clean(
				ScalarValue::string($input['sourceApp'] ?? ''),
				ScalarValue::string($input['sourceRef'] ?? ''),
				ScalarValue::string($input['displayLabel'] ?? ''),
				isset($input['urlSnapshot']) && is_string($input['urlSnapshot']) ? $input['urlSnapshot'] : null,
			);
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException('Check the reference details and try again.', [$e->getMessage() => 'invalid']);
		}
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::EXTERNAL_REFS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'scope_type' => $qb->createNamedParameter('book'),
			'scope_id' => $qb->createNamedParameter($bookId, IQueryBuilder::PARAM_INT),
			'source_app' => $qb->createNamedParameter($clean['sourceApp']),
			'source_ref' => $qb->createNamedParameter($clean['sourceRef']),
			'display_label' => $qb->createNamedParameter($clean['displayLabel']),
			'url_snapshot' => $qb->createNamedParameter($clean['urlSnapshot']),
			'linked_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'linked_by' => $qb->createNamedParameter($userId),
		])->executeStatement();
		$id = (int)$qb->getLastInsertId();
		$this->audit->log($userId, 'external_ref.added', 'external_ref', (string)$id, ['sourceApp' => $clean['sourceApp']]);

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::EXTERNAL_REFS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		return $this->normalize($row, $userId);
	}

	public function delete(string $userId, int $refId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(Schema::EXTERNAL_REFS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($refId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			throw new NotFoundException();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(Schema::EXTERNAL_REFS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($refId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		$this->audit->log($userId, 'external_ref.removed', 'external_ref', (string)$refId, []);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize(array $row, string $userId): array
	{
		$sourceApp = (string)$row['source_app'];
		return [
			'id' => (int)$row['id'],
			'scopeType' => (string)$row['scope_type'],
			'scopeId' => (int)$row['scope_id'],
			'sourceApp' => $sourceApp,
			'sourceRef' => (string)$row['source_ref'],
			'displayLabel' => (string)$row['display_label'],
			'urlSnapshot' => $row['url_snapshot'] !== null ? (string)$row['url_snapshot'] : null,
			// Snapshot is never authoritative: the sibling may be disabled/removed.
			'available' => $this->isEnabledFor($sourceApp, $userId),
			'linkedAt' => (int)$row['linked_at'],
		];
	}

	private function isEnabledFor(string $appId, string $userId): bool
	{
		try {
			$user = \OCP\Server::get(\OCP\IUserManager::class)->get($userId);
			return $user !== null && $this->appManager->isEnabledForUser($appId, $user);
		} catch (\Throwable) {
			return false;
		}
	}
}
