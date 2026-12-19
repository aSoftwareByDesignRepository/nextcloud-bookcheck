<?php

declare(strict_types=1);

namespace OCA\BookCheck\Command;

use OCA\BookCheck\Service\ConversionService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * FM-29 ops worker: `occ bookcheck:conversion-worker [--max=2]`.
 * Runs queued conversion jobs without serving any content.
 */
class ConversionWorker extends Command
{
	public function __construct(private ConversionService $conversions)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('bookcheck:conversion-worker')
			->setDescription('Process queued BookCheck ebook conversion jobs')
			->addOption('max', null, InputOption::VALUE_REQUIRED, 'Maximum jobs to claim (1-5)', '2');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$max = (int)$input->getOption('max');
		$stats = $this->conversions->runQueued($max);
		$output->writeln(sprintf(
			'BookCheck conversion worker: claimed=%d done=%d failed=%d',
			$stats['claimed'],
			$stats['done'],
			$stats['failed'],
		));
		return Command::SUCCESS;
	}
}
