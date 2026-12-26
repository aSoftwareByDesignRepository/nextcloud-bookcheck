<?php

declare(strict_types=1);

namespace OCA\BookCheck\Public;

use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Util\AttentionAggregator;
use OCP\IDBConnection;

/**
 * FM-28 / FC-0.4: read-only, actor-scoped `check.attention` capability.
 *
 * Returns identifiers/counts only. Kinds cover pending human-confirm work:
 * dock review items, pending request approvals (moderator only) and unresolved
 * sync conflicts. Missing/empty data returns nothing; sibling probes are not
 * touched here.
 *
 * This is OCP glue only: no cross-app SQL, no session, no file content.
 */
class CheckAttention
{
	public const FACADE_VERSION = 1;

	public function __construct(
		private IDBConnection $db,
		private AccessControlService $access,
		private AttentionAggregator $aggregator,
	) {
	}

	/**
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}>
	 */
	public function itemsForActor(string $userId): array
	{
		if ($userId === '' || !$this->access->canUseApp($userId)) {
			return [];
		}
		return $this->aggregator->items(
			[
				'dockReview' => $this->count('bkc_dock_items', $userId),
				'requestPending' => $this->count('bkc_requests', $userId),
				'syncConflict' => 0, // conflicts are resolved inline; none are persisted
			],
			$this->access->isAppAdmin($userId),
		);
	}

	/**
	 * Count rows for the actor when the table exists (modules land over time).
	 */
	private function count(string $table, string $userId): int
	{
		if (!$this->db->tableExists($table)) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
