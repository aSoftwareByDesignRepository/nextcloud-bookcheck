<?php

declare(strict_types=1);

namespace OCA\BookCheck\BackgroundJob;

use OCA\BookCheck\Service\MailSendService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

/**
 * FM-15: deliver queued emails. Re-queues itself while work remains; the
 * per-row CAS claim makes duplicate workers harmless.
 */
class MailSendJob extends QueuedJob
{
	public function __construct(
		ITimeFactory $time,
		private MailSendService $sends,
		private IJobList $jobs,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void
	{
		$stats = $this->sends->process(20);
		if (($stats['processed'] ?? 0) > 0) {
			$this->jobs->add(self::class);
		}
	}
}
