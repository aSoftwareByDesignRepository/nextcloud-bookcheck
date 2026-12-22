<?php

declare(strict_types=1);

namespace OCA\BookCheck\Flow;

use OCP\EventDispatcher\Event;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\GenericEntityEvent;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IRuleMatcher;

/**
 * FM-19 Flow entity: exposes BookCheck's automation events to admin-configured
 * flows. The payload stays minimal (ids only), and a rule may only run for the
 * user who triggered the event.
 */
final class BookFlowEntity implements IEntity
{
	private ?BookFlowEvent $event = null;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getName(): string
	{
		return $this->l10n->t('Book');
	}

	public function getIcon(): string
	{
		return $this->urlGenerator->imagePath('bookcheck', 'app-dark.svg');
	}

	/** @return list<GenericEntityEvent> */
	public function getEvents(): array
	{
		return [
			new GenericEntityEvent($this->l10n->t('Book finished'), BookFinishedEvent::class),
			new GenericEntityEvent($this->l10n->t('Requested book available'), RequestAvailableEvent::class),
		];
	}

	public function prepareRuleMatcher(IRuleMatcher $ruleMatcher, string $eventName, Event $event): void
	{
		$ruleMatcher->setEntity($this);
		if (!$event instanceof BookFlowEvent) {
			return;
		}
		$this->event = $event;
		// WorkflowEngine's RuleMatcher offers this beyond the OCP interface.
		if (method_exists($ruleMatcher, 'setEntitySubject')) {
			$ruleMatcher->setEntitySubject($this, $event->getSubjectId());
		}
	}

	public function isLegitimatedForUserId(string $userId): bool
	{
		return $this->event !== null && $userId !== '' && $this->event->getUserId() === $userId;
	}
}
