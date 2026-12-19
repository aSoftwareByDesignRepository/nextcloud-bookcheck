<?php

declare(strict_types=1);

namespace OCA\BookCheck\BackgroundJob;

use OCA\BookCheck\Service\LibraryService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IDBConnection;
use OCA\BookCheck\Migration\Schema;

class ScanJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private IDBConnection $db,
		private LibraryService $libraries,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	protected function run($argument): void {
		// Bounded scan: scan one batch per library per run (M1 baseline).
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'user_id')->from(Schema::LIBRARIES)->setMaxResults(50);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			try {
				$this->libraries->scanLibrary((string)$row['user_id'], (int)$row['id'], 100);
			} catch (\Throwable) {
				// best-effort background scan; next run retries
			}
		}
	}
}
