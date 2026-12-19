<?php

declare(strict_types=1);

namespace OCA\BookCheck\Listener;

use OCA\BookCheck\Service\UserDataService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * FM-25 / AC-25-4: clean up BookCheck data when the Nextcloud account is
 * deleted. Failures are logged and never abort account deletion.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener
{
	public function __construct(
		private UserDataService $userData,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		try {
			$this->userData->erase($uid);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck cleanup after account deletion failed', [
				'userId' => $uid,
				'errorClass' => $e::class,
			]);
		}
	}
}
