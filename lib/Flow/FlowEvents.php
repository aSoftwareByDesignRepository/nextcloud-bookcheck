<?php

declare(strict_types=1);

namespace OCA\BookCheck\Flow;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * FM-19: dispatch Flow events without letting a failing Flow listener break
 * the book save / request transition that emitted them (AC-19-5).
 */
final class FlowEvents
{
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
	) {
	}

	public function bookFinished(string $userId, int $bookId): void
	{
		$this->dispatch(new BookFinishedEvent($userId, $bookId));
	}

	public function requestAvailable(string $userId, int $requestId): void
	{
		$this->dispatch(new RequestAvailableEvent($userId, $requestId));
	}

	private function dispatch(BookFlowEvent $event): void
	{
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (\Throwable $e) {
			// Flow is automation: its failure must never roll back user data.
			$this->logger->warning('BookCheck Flow listener failed', [
				'event' => $event::class,
				'errorClass' => $e::class,
			]);
		}
	}
}
