<?php

declare(strict_types=1);

namespace OCA\BookCheck\BackgroundJob;

use OCA\BookCheck\Service\ConversionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * FM-29: bounded conversion worker. Claims at most two queued jobs per run;
 * request threads never block on conversion.
 */
class ConversionJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private ConversionService $conversions,
	) {
		parent::__construct($time);
		$this->setInterval(120);
	}

	protected function run($argument): void
	{
		$this->conversions->runQueued(2);
	}
}
