<?php

declare(strict_types=1);

namespace OCA\BookCheck\Command;

use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * FM-25 / NFR-24: bounded retention purge.
 *
 * Defaults are a DRY RUN; --force performs the deletes. Only BookCheck's own
 * metadata rows are removed (never Nextcloud Files, never shared metadata
 * caches, never the security audit trail's recent entries):
 * - terminal conversion jobs older than the retention window,
 * - import-run reports older than the retention window,
 * - audit rows older than the audit retention window.
 */
class PurgeCommand extends Command
{
	public function __construct(private IDBConnection $db)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('bookcheck:purge')
			->setDescription('Purge expired BookCheck metadata (dry run by default)')
			->addOption('force', null, InputOption::VALUE_NONE, 'Actually delete rows (otherwise a dry run)')
			->addOption('conversion-days', null, InputOption::VALUE_REQUIRED, 'Retention for finished conversion jobs', '30')
			->addOption('import-days', null, InputOption::VALUE_REQUIRED, 'Retention for import reports', '90')
			->addOption('idempotency-days', null, InputOption::VALUE_REQUIRED, 'Retention for replayable request keys', '7')
			->addOption('audit-days', null, InputOption::VALUE_REQUIRED, 'Retention for audit log rows', '180');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$force = (bool)$input->getOption('force');
		$windows = [
			'conversion' => max(1, (int)$input->getOption('conversion-days')),
			'import' => max(1, (int)$input->getOption('import-days')),
			'idempotency' => max(1, (int)$input->getOption('idempotency-days')),
			'audit' => max(1, (int)$input->getOption('audit-days')),
		];
		$now = time();

		$counts = [];
		$counts['conversion_jobs'] = $this->countOlderThan(Schema::CONVERSION_JOBS, 'updated_at', $now - $windows['conversion'] * 86400, [
			['status', ['failed', 'cancelled', 'expired'], 'in'],
		]);
		$counts['import_runs'] = $this->countOlderThan(Schema::IMPORT_RUNS, 'created_at', $now - $windows['import'] * 86400);
		$counts['idempotency'] = $this->countOlderThan(Schema::IDEMPOTENCY, 'created_at', $now - $windows['idempotency'] * 86400);
		$counts['audit_rows'] = $this->countOlderThan(Schema::AUDIT, 'created_at', $now - $windows['audit'] * 86400);

		foreach ($counts as $table => $count) {
			$output->writeln(sprintf('  %s: %d row(s) past retention', $table, $count));
		}

		if (!$force) {
			$output->writeln('<comment>Dry run: nothing deleted. Re-run with --force to purge.</comment>');
			return Command::SUCCESS;
		}

		$deleted = [];
		$deleted['conversion_jobs'] = $this->deleteOlderThan(Schema::CONVERSION_JOBS, 'updated_at', $now - $windows['conversion'] * 86400, [
			['status', ['failed', 'cancelled', 'expired'], 'in'],
		]);
		$deleted['import_runs'] = $this->deleteOlderThan(Schema::IMPORT_RUNS, 'created_at', $now - $windows['import'] * 86400);
		$deleted['idempotency'] = $this->deleteOlderThan(Schema::IDEMPOTENCY, 'created_at', $now - $windows['idempotency'] * 86400);
		$deleted['audit_rows'] = $this->deleteOlderThan(Schema::AUDIT, 'created_at', $now - $windows['audit'] * 86400);
		foreach ($deleted as $table => $count) {
			$output->writeln(sprintf('  %s: deleted %d', $table, $count));
		}
		$output->writeln('<info>BookCheck purge finished. Book files were not touched.</info>');
		return Command::SUCCESS;
	}

	/**
	 * @param list<array{0:string,1:mixed,2?:string}> $conditions
	 */
	private function countOlderThan(string $table, string $column, int $cutoff, array $conditions = []): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->lt($column, $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
		$this->applyConditions($qb, $conditions);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** @param list<array{0:string,1:mixed,2?:string}> $conditions */
	private function deleteOlderThan(string $table, string $column, int $cutoff, array $conditions = []): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->lt($column, $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
		$this->applyConditions($qb, $conditions);
		return $qb->executeStatement();
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param list<array{0:string,1:mixed,2?:string}> $conditions
	 */
	private function applyConditions(IQueryBuilder $qb, array $conditions): void
	{
		foreach ($conditions as [$column, $value, $op]) {
			if (($op ?? '') === 'in' && is_array($value)) {
				$qb->andWhere($qb->expr()->in($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR_ARRAY)));
			} else {
				$qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value)));
			}
		}
	}
}
