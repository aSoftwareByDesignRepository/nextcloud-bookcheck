<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Repair\UninstallDropTables;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * FM-25 / AC-25-2: the removal path drops every BookCheck table (current and
 * legacy), all app config and all appdata caches - simulated against mocks so
 * the live app directory is never removed.
 */
final class UninstallDropTablesTest extends TestCase
{
	public function testDropAllCoversEveryTableConfigAndCache(): void
	{
		$tables = array_merge(Schema::tableNames(), ['bkc_license_state', 'bkc_seats', 'bkc_mobile_seats', 'bkc_mobile_devices']);
		$dropped = [];
		$db = $this->createMock(IDBConnection::class);
		$db->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_MYSQL);
		$db->method('tableExists')->willReturnCallback(function (string $table): bool {
			// Pretend every table exists; a real instance has most of them.
			return true;
		});
		$db->method('dropTable')->willReturnCallback(function (string $table) use (&$dropped): void {
			$dropped[] = $table;
		});
		$db->expects(self::exactly(2))->method('executeStatement')->withConsecutive(
			['SET FOREIGN_KEY_CHECKS=0'],
			['SET FOREIGN_KEY_CHECKS=1'],
		);

		$config = $this->createMock(IConfig::class);
		$config->expects(self::once())->method('deleteAppValues')->with('bookcheck');

		$entry = $this->createMock(ISimpleFile::class);
		$entry->expects(self::once())->method('delete');
		$appData = $this->createMock(IAppData::class);
		$appData->method('getDirectoryListing')->willReturn([$entry]);

		$output = $this->createMock(IOutput::class);
		$repair = new UninstallDropTables($db, $config, $appData);
		$repair->dropAll($output);

		sort($tables);
		sort($dropped);
		self::assertSame($tables, $dropped, 'every current and legacy table is dropped exactly once');
	}

	public function testDropAllSurvivesOneFailingTable(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_POSTGRES);
		$db->method('tableExists')->willReturn(true);
		$db->method('dropTable')->willThrowException(new \RuntimeException('locked'));
		$config = $this->createMock(IConfig::class);
		$config->expects(self::once())->method('deleteAppValues');
		$appData = $this->createMock(IAppData::class);
		$appData->method('getDirectoryListing')->willThrowException(new \RuntimeException('no appdata'));
		$output = $this->createMock(IOutput::class);
		$output->expects(self::atLeastOnce())->method('warning');

		(new UninstallDropTables($db, $config, $appData))->dropAll($output);
		self::assertTrue(true, 'cleanup is best effort and never aborts the removal');
	}
}
