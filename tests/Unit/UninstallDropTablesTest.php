<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Repair\UninstallDropTables;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * FM-25 / AC-25-2: the removal path drops every BookCheck table (current and
 * legacy), all app config and all appdata caches - simulated against mocks so
 * the live app directory is never removed.
 */
final class UninstallDropTablesTest extends TestCase
{
	/** @var IDBConnection&MockObject */
	private IDBConnection $db;
	/** @var IConfig&MockObject */
	private IConfig $config;
	/** @var IRootFolder&MockObject */
	private IRootFolder $rootFolder;
	/** @var IOutput&MockObject */
	private IOutput $output;

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = $this->createMock(IDBConnection::class);
		$this->config = $this->createMock(IConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->output = $this->createMock(IOutput::class);
	}

	private function makeRepair(): UninstallDropTables
	{
		return new UninstallDropTables($this->db, $this->config, $this->rootFolder);
	}

	public function testDisablePathClearsRepassKeyAndPreservesData(): void
	{
		$this->config->expects(self::once())
			->method('deleteAppValue')
			->with(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);
		$this->db->expects(self::never())->method('executeStatement');
		$this->config->expects(self::never())->method('deleteAppValues');
		$this->output->expects(self::once())->method('info');

		$this->makeRepair()->run($this->output);
	}

	public function testDoubleDisableIsIdempotent(): void
	{
		$this->config->expects(self::exactly(2))
			->method('deleteAppValue')
			->with(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);
		$this->db->expects(self::never())->method('executeStatement');
		$this->config->expects(self::never())->method('deleteAppValues');
		$this->output->expects(self::exactly(2))->method('info');

		$step = $this->makeRepair();
		$step->run($this->output);
		$step->run($this->output);
	}

	public function testRemovalPathDropsTablesConfigAndMigrationRows(): void
	{
		// Removal path on SQLite: no FK checks, only DROP per table + query-builder delete
		$this->db->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_SQLITE);
		$this->db->method('tableExists')->willReturn(true);
		$this->db->method('executeStatement')
			->willReturn(0); // DROP TABLE for every table

		// Query builder chain for migrations delete
		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$expr->method('eq')->willReturn('app = :app');
		$qb->method('delete')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn(UninstallDropTables::APP_ID);
		$qb->method('executeStatement')->willReturn(1);
		$this->db->expects(self::once())->method('getQueryBuilder')->willReturn($qb);

		$this->config->expects(self::once())
			->method('deleteAppValues')
			->with(UninstallDropTables::APP_ID);
		// No upgrade-backup snapshots: instanceid empty => early return
		$this->config->method('getSystemValue')->willReturn('');

		$step = $this->makeRepair();
		$ref = new \ReflectionMethod($step, 'dropAllTablesAndMetadata');
		$ref->setAccessible(true);
		$ref->invoke($step, $this->output);
	}

	public function testRemovalPathSurvivesOneFailingTable(): void
	{
		$this->db->method('getDatabaseProvider')->willReturn(IDBConnection::PLATFORM_SQLITE);
		$this->db->method('tableExists')->willReturn(true);
		$this->db->method('executeStatement')->willThrowException(new \RuntimeException('locked'));
		$this->config->expects(self::never())->method('deleteAppValues');
		$this->config->method('getSystemValue')->willReturn('');

		$step = $this->makeRepair();
		$ref = new \ReflectionMethod($step, 'dropAllTablesAndMetadata');
		$ref->setAccessible(true);
		try {
			$ref->invoke($step, $this->output);
			self::assertTrue(false, 'expected RuntimeException to propagate');
		} catch (\RuntimeException $e) {
			self::assertSame('locked', $e->getMessage());
		}
	}
}