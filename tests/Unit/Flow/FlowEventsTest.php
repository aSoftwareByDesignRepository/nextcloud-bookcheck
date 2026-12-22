<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit\Flow;

use OCA\BookCheck\Flow\BookFinishedEvent;
use OCA\BookCheck\Flow\FlowEvents;
use OCA\BookCheck\Flow\RequestAvailableEvent;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class FlowEventsTest extends TestCase
{
	public function testDispatchesTypedMinimalEvents(): void
	{
		$seen = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function ($event) use (&$seen) {
			$seen[] = $event;
			return $event;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$flow = new FlowEvents($dispatcher, $logger);

		$flow->bookFinished('alice', 42);
		$flow->requestAvailable('mod', 7);

		self::assertCount(2, $seen);
		self::assertInstanceOf(BookFinishedEvent::class, $seen[0]);
		self::assertSame('alice', $seen[0]->getUserId());
		self::assertSame(42, $seen[0]->getSubjectId());
		self::assertInstanceOf(RequestAvailableEvent::class, $seen[1]);
	}

	public function testFailingListenerNeverBreaksTheCaller(): void
	{
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willThrowException(new \RuntimeException('flow exploded'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');
		$flow = new FlowEvents($dispatcher, $logger);

		$flow->bookFinished('alice', 42);
		self::assertTrue(true, 'no exception escaped');
	}
}
