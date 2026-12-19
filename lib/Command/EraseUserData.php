<?php

declare(strict_types=1);

namespace OCA\BookCheck\Command;

use OCA\BookCheck\Service\UserDataService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * FM-25 ops command: erase one user's BookCheck data (Files untouched).
 * Destructive, so it requires an explicit --force.
 */
class EraseUserData extends Command
{
	public function __construct(private UserDataService $userData)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('bookcheck:erase-user')
			->setDescription('Erase one user\'s BookCheck data (book files are never touched)')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Nextcloud user id')
			->addOption('force', null, InputOption::VALUE_NONE, 'Actually erase (required)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$user = trim((string)$input->getOption('user'));
		if ($user === '') {
			$output->writeln('<error>--user is required.</error>');
			return Command::FAILURE;
		}
		if (!$input->getOption('force')) {
			$output->writeln('<comment>Dry run: nothing was deleted. Re-run with --force to erase the user\'s BookCheck data.</comment>');
			return Command::SUCCESS;
		}
		$counts = $this->userData->erase($user);
		foreach ($counts as $table => $count) {
			$output->writeln(sprintf('  %s: %d', $table, $count));
		}
		$output->writeln('<info>BookCheck data erased. Nextcloud Files were not touched.</info>');
		return Command::SUCCESS;
	}
}
