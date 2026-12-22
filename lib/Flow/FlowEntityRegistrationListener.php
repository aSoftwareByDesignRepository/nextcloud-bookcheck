<?php

declare(strict_types=1);

namespace OCA\BookCheck\Flow;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\WorkflowEngine\Events\RegisterEntitiesEvent;

/** @implements IEventListener<RegisterEntitiesEvent> */
final class FlowEntityRegistrationListener implements IEventListener
{
	public function __construct(private readonly BookFlowEntity $entity) {
	}

	public function handle(Event $event): void
	{
		if ($event instanceof RegisterEntitiesEvent) {
			$event->registerEntity($this->entity);
		}
	}
}
