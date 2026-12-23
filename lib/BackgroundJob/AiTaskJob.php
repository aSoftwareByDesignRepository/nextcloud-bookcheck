<?php

declare(strict_types=1);

namespace OCA\BookCheck\BackgroundJob;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Service\AiService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * FM-20: advances scheduled TaskProcessing jobs and stores validated guides.
 * Runs every five minutes; the explicit process endpoint uses the same path.
 */
class AiTaskJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private IDBConnection $db,
		private AiService $ai,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	/** @param mixed $argument */
	protected function run($argument): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('user_id')->from(Schema::AI_JOBS)
			->where($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
			->setMaxResults(50);
		$result = $qb->executeQuery();
		$users = array_map(static fn(array $row): string => (string)$row['user_id'], $result->fetchAll());
		$result->closeCursor();
		foreach ($users as $userId) {
			try {
				$this->ai->processJobs($userId);
			} catch (\Throwable $e) {
				$this->logger->warning('BookCheck AI job processing failed', ['userId' => $userId, 'exception' => $e]);
			}
		}
	}
}
