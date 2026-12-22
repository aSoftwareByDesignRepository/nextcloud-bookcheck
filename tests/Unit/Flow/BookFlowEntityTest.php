<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit\Flow;

use OCA\BookCheck\Flow\BookFinishedEvent;
use OCA\BookCheck\Flow\BookFlowEntity;
use OCA\BookCheck\Flow\RequestAvailableEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\GenericEntityEvent;
use OCP\WorkflowEngine\IRuleMatcher;
use PHPUnit\Framework\TestCase;

final class BookFlowEntityTest extends TestCase
{
	private BookFlowEntity $entity;

	protected function setUp(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('imagePath')->willReturn('/apps/bookcheck/img/app-dark.svg');
		$this->entity = new BookFlowEntity($l10n, $url);
	}

	public function testEventsAreTheDispatchedEventClasses(): void
	{
		$events = $this->entity->getEvents();
		self::assertCount(2, $events);
		self::assertContainsOnlyInstancesOf(GenericEntityEvent::class, $events);
		self::assertSame(BookFinishedEvent::class, $events[0]->getEventName());
		self::assertSame(RequestAvailableEvent::class, $events[1]->getEventName());
	}

	public function testIconAndNameAreNonEmpty(): void
	{
		self::assertSame('Book', $this->entity->getName());
		self::assertSame('/apps/bookcheck/img/app-dark.svg', $this->entity->getIcon());
	}

	public function testRuleMatcherReceivesTheEntity(): void
	{
		$matcher = $this->createMock(IRuleMatcher::class);
		$matcher->expects(self::once())->method('setEntity')->with($this->entity);
		$this->entity->prepareRuleMatcher($matcher, BookFinishedEvent::class, new BookFinishedEvent('alice', 5));
	}

	public function testOnlyTheActingUserIsLegitimated(): void
	{
		self::assertFalse($this->entity->isLegitimatedForUserId('alice'), 'no event yet');
		$matcher = $this->createMock(IRuleMatcher::class);
		$this->entity->prepareRuleMatcher($matcher, BookFinishedEvent::class, new BookFinishedEvent('alice', 5));
		self::assertTrue($this->entity->isLegitimatedForUserId('alice'));
		self::assertFalse($this->entity->isLegitimatedForUserId('bob'));
		self::assertFalse($this->entity->isLegitimatedForUserId(''));
	}
}
