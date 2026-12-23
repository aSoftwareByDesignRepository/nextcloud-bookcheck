<?php

declare(strict_types=1);

namespace OCA\BookCheck\Repair;

use OCA\BookCheck\Migration\Schema;
use OCP\Files\IAppData;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * FM-25 / AC-25-2: drop BookCheck tables, config and appdata only on real app
 * removal; a disable (including auto-disable during an upgrade) preserves all
 * data. Files are never touched.
 */
final class UninstallDropTables implements IRepairStep
{
	public const APP_ID = 'bookcheck';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly IAppData $appData,
	) {
	}

	public function getName(): string
	{
		return 'Drop BookCheck tables and install metadata on uninstall';
	}

	public function run(IOutput $output): void
	{
		if (!UninstallRepairFlow::isRemovalContext()) {
			// Disable path: keep tables, config and caches for a later re-enable.
			$output->info('bookcheck: preserving data on disable. Tables, settings and caches are kept until the app is removed.');
			return;
		}
		$this->dropAll($output);
	}

	/**
	 * The destructive half, separated so it can be exercised against mocks
	 * (a disposable-instance simulation) without removing the live app.
	 */
	public function dropAll(IOutput $output): void
	{
		$provider = $this->db->getDatabaseProvider();
		$fkChecksDisabled = false;
		if ($provider === IDBConnection::PLATFORM_MYSQL) {
			$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
			$fkChecksDisabled = true;
		}
		try {
			// Tables from earlier builds that no longer exist in the schema.
			// Dropping them keeps uninstall orphan-free on upgraded instances.
			$legacyTables = ['bkc_license_state', 'bkc_seats', 'bkc_mobile_seats', 'bkc_mobile_devices'];
			foreach (array_merge(Schema::tableNames(), $legacyTables) as $table) {
				try {
					if ($this->db->tableExists($table)) {
						$this->db->dropTable($table);
						$output->info('BookCheck: dropped ' . $table);
					}
				} catch (\Throwable $e) {
					$output->warning('BookCheck: could not drop ' . $table . ': ' . $e::class);
				}
			}
		} finally {
			if ($fkChecksDisabled) {
				$this->db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
			}
		}

		try {
			$this->config->deleteAppValues(self::APP_ID);
		} catch (\Throwable $e) {
			$output->warning('BookCheck: could not delete app config: ' . $e::class);
		}

		// Appdata caches (covers, converted outputs) are rebuildable; remove them all.
		// best-effort: uninstall proceeds even when a cache entry cannot be removed.
		try {
			foreach ($this->appData->getDirectoryListing() as $entry) {
				$entry->delete();
			}
		} catch (\Throwable $e) {
			$output->warning('BookCheck: could not clear appdata caches: ' . $e::class);
		}

		$output->info('bookcheck: uninstall cleanup complete.');
	}
}
