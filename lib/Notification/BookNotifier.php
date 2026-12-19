<?php

declare(strict_types=1);

namespace OCA\BookCheck\Notification;

use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-19 / FM-25: renders BookCheck notifications (assigned reading due,
 * dock review, request state, sync conflict). Subjects carry identifiers
 * only; book titles/annotation text never travel in notifications.
 */
class BookNotifier implements INotifier
{
	public const APP = 'bookcheck';
	public const SUBJECT_ASSIGNED_DUE = 'assigned_reading_due';
	public const SUBJECT_DOCK_READY = 'dock_ready';
	public const SUBJECT_REQUEST_UPDATED = 'request_updated';
	public const SUBJECT_SYNC_CONFLICT = 'sync_conflict';

	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string
	{
		return self::APP;
	}

	public function getName(): string
	{
		return $this->l10nFactory->get(self::APP)->t('BookCheck');
	}

	public function prepare(INotification $notification, string $languageCode): INotification
	{
		if ($notification->getApp() !== self::APP) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(self::APP, $languageCode);
		$subject = (string)$notification->getSubject();
		$params = $notification->getSubjectParameters();

		switch ($subject) {
			case self::SUBJECT_ASSIGNED_DUE:
				$title = $this->param($params, 'title');
				$due = $this->param($params, 'dueDate');
				$notification->setParsedSubject($l->t('Reading assigned: %1$s (due %2$s)', [$title, $due]));
				$notification->setParsedMessage($l->t('Open it in BookCheck to keep your progress in sync.'));
				$notification->setLink($this->urlGenerator->linkToRouteAbsolute('bookcheck.page.index'));
				break;
			case self::SUBJECT_DOCK_READY:
				$count = ScalarValue::int($params['count'] ?? 0) ?? 0;
				$notification->setParsedSubject($l->n('One book is waiting in your Library Dock', '%s books are waiting in your Library Dock', $count));
				$notification->setLink($this->urlGenerator->linkToRouteAbsolute('bookcheck.page.library'));
				break;
			case self::SUBJECT_REQUEST_UPDATED:
				$state = ScalarValue::string($params['state'] ?? '');
				$notification->setParsedSubject($l->t('Your book request is now %s', [$state]));
				$notification->setLink($this->urlGenerator->linkToRouteAbsolute('bookcheck.page.index'));
				break;
			case self::SUBJECT_SYNC_CONFLICT:
				$notification->setParsedSubject($l->t('Your reading position changed on another device'));
				$notification->setParsedMessage($l->t('Open BookCheck to choose which position to keep.'));
				$notification->setLink($this->urlGenerator->linkToRouteAbsolute('bookcheck.page.library'));
				break;
			default:
				throw new UnknownNotificationException();
		}

		$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(self::APP, 'app-dark.svg')));
		return $notification;
	}

	/** @param array<string,mixed> $params */
	private function param(array $params, string $key): string
	{
		$value = $params[$key] ?? '';
		return is_scalar($value) ? (string)$value : '';
	}
}
