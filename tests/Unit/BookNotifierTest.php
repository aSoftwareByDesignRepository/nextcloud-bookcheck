<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Notification\BookNotifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\TestCase;

/** FM-19/FM-03: every BookCheck notification subject renders, identifiers only. */
final class BookNotifierTest extends TestCase
{
	private BookNotifier $notifier;

	protected function setUp(): void
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn(string $text, array $params = []): string => vsprintf($text, $params));
		$l->method('n')->willReturnCallback(fn(string $single, string $plural, int $count): string => $count === 1 ? $single : str_replace('%s', (string)$count, $plural));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('http://localhost/apps/bookcheck/');
		$url->method('getAbsoluteURL')->willReturn('http://localhost/apps/bookcheck/img/app-dark.svg');
		$this->notifier = new BookNotifier($factory, $url);
	}

	private function notification(string $app, string $subject, array $params): INotification
	{
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn($app);
		$n->method('getSubject')->willReturn($subject);
		$n->method('getSubjectParameters')->willReturn($params);
		$n->method('setParsedSubject')->willReturnSelf();
		$n->method('setParsedMessage')->willReturnSelf();
		$n->method('setLink')->willReturnSelf();
		$n->method('setIcon')->willReturnSelf();
		return $n;
	}

	public function testDockReadyUsesPluralAndNeverATitle(): void
	{
		$one = $this->notification('bookcheck', BookNotifier::SUBJECT_DOCK_READY, ['count' => 1]);
		$one->expects(self::once())->method('setParsedSubject')->with('One book is waiting in your Library Dock');
		$this->notifier->prepare($one, 'en');

		$many = $this->notification('bookcheck', BookNotifier::SUBJECT_DOCK_READY, ['count' => 3]);
		$many->expects(self::once())->method('setParsedSubject')->with('3 books are waiting in your Library Dock');
		$this->notifier->prepare($many, 'en');
	}

	public function testAssignedDueCarriesTitleAndDate(): void
	{
		$n = $this->notification('bookcheck', BookNotifier::SUBJECT_ASSIGNED_DUE, ['title' => 'A Book', 'dueDate' => '2026-12-31']);
		$n->expects(self::once())->method('setParsedSubject')->with('Reading assigned: A Book (due 2026-12-31)');
		$this->notifier->prepare($n, 'en');
	}

	public function testRequestUpdatedRendersTheState(): void
	{
		$n = $this->notification('bookcheck', BookNotifier::SUBJECT_REQUEST_UPDATED, ['state' => 'approved']);
		$n->expects(self::once())->method('setParsedSubject')->with('Your book request is now approved');
		$this->notifier->prepare($n, 'en');
	}

	public function testUnknownSubjectAndForeignAppAreRejected(): void
	{
		$this->expectException(UnknownNotificationException::class);
		$this->notifier->prepare($this->notification('bookcheck', 'nope', []), 'en');
	}

	public function testForeignAppIsRejected(): void
	{
		$this->expectException(UnknownNotificationException::class);
		$this->notifier->prepare($this->notification('other', BookNotifier::SUBJECT_DOCK_READY, []), 'en');
	}
}
