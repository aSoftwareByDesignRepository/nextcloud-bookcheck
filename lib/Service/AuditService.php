<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Migration\Schema;
use OCP\IDBConnection;

class AuditService {
	public function __construct(private IDBConnection $db) {
	}

	/** @param array<string,mixed> $detail */
	public function log(?string $actorUserId, string $action, ?string $targetType = null, ?string $targetId = null, array $detail = []): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::AUDIT)->values([
				'actor_user_id' => $qb->createNamedParameter($actorUserId),
				'action' => $qb->createNamedParameter($action),
				'target_type' => $qb->createNamedParameter($targetType),
				'target_id' => $qb->createNamedParameter($targetId),
				'detail_json' => $qb->createNamedParameter($detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
				'created_at' => $qb->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (\Throwable) {
			// Audit must not break user flow; failure is logged by caller context if needed.
		}
	}
}
