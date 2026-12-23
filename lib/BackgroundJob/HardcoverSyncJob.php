<?php

declare(strict_types=1);

namespace OCA\BookCheck\BackgroundJob;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Service\HardcoverService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-14: debounced Hardcover queue. One run enqueues recent changes for every
 * user with sync enabled and drains their queue; failures stay in the queue
 * with bounded backoff instead of being lost.
 */
class HardcoverSyncJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private IDBConnection $db,
		private HardcoverService $service,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	/** @param mixed $argument */
	protected function run($argument): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id')->from(Schema::HC_STATE)
			->where($qb->expr()->eq('enabled', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('token_encrypted'))
			->setMaxResults(50);
		$result = $qb->executeQuery();
		$users = array_map(static fn(array $row): string => (string)$row['user_id'], $result->fetchAll());
		$result->closeCursor();
		foreach ($users as $userId) {
			try {
				$this->service->enqueueRecent($userId);
				$this->service->processQueue($userId);
			} catch (\Throwable $e) {
				$this->logger->warning('BookCheck Hardcover sync failed', ['userId' => $userId, 'exception' => $e]);
			}
		}
	}
}
