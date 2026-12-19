<?php

declare(strict_types=1);

namespace OCA\BookCheck\Command;

use OCA\BookCheck\Migration\Schema;
use OCA\BookCheck\Service\LibraryService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * FM-02/FM-23: `occ bookcheck:scan --user=UID|--all`.
 *
 * Per-user scanning always resolves that user's own folder through the
 * authority service; the command never serves content and prints counts only.
 */
class ScanCommand extends Command
{
	public function __construct(
		private IDBConnection $db,
		private LibraryService $libraries,
		private IUserManager $userManager,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('bookcheck:scan')
			->setDescription('Scan BookCheck libraries for one user or all users')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Nextcloud user id')
			->addOption('all', null, InputOption::VALUE_NONE, 'Scan every user with libraries')
			->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max files per library', '200');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = trim((string)$input->getOption('user'));
		$all = (bool)$input->getOption('all');
		$limit = max(1, min(1000, (int)$input->getOption('limit')));

		if (!$all && $user === '') {
			$output->writeln('<error>Pass --user=UID or --all.</error>');
			return Command::FAILURE;
		}
		if (!$all && $this->userManager->get($user) === null) {
			$output->writeln('<error>Unknown user.</error>');
			return Command::FAILURE;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'user_id', 'name')->from(Schema::LIBRARIES)
			->orderBy('id', 'ASC');
		if (!$all) {
			$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)));
		}
		$result = $qb->executeQuery();
		$libraries = $result->fetchAll();
		$result->closeCursor();

		if ($libraries === []) {
			$output->writeln('<comment>No libraries to scan.</comment>');
			return Command::SUCCESS;
		}

		$totals = ['scanned' => 0, 'added' => 0, 'updated' => 0, 'skipped' => 0, 'unchanged' => 0, 'errors' => 0, 'pruned' => 0];
		foreach ($libraries as $library) {
			try {
				$stats = $this->libraries->scanLibrary((string)$library['user_id'], (int)$library['id'], $limit);
				foreach ($totals as $key => $_) {
					$totals[$key] += (int)($stats[$key] ?? 0);
				}
				$output->writeln(sprintf(
					'  library %d (%s): scanned=%d added=%d updated=%d skipped=%d unchanged=%d errors=%d pruned=%d',
					(int)$library['id'],
					(string)$library['name'],
					$stats['scanned'], $stats['added'], $stats['updated'], $stats['skipped'], $stats['unchanged'], $stats['errors'], $stats['pruned'],
				));
			} catch (\Throwable $e) {
				$output->writeln(sprintf('  library %d: <error>%s</error>', (int)$library['id'], $e::class));
			}
		}
		$output->writeln(sprintf(
			'BookCheck scan finished: scanned=%d added=%d updated=%d skipped=%d errors=%d pruned=%d',
			$totals['scanned'], $totals['added'], $totals['updated'], $totals['skipped'], $totals['errors'], $totals['pruned'],
		));
		return Command::SUCCESS;
	}
}
