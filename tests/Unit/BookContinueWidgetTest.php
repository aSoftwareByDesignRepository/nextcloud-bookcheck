<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Dashboard\BookContinueWidget;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ProgressService;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * FM-19 / AC-19-2/3: the dashboard widget is access-door scoped, has an
 * honest empty state, and contains no assigned-reading surface when the
 * LearnCheck sibling is absent.
 */
final class BookContinueWidgetTest extends TestCase
{
	private function widget(AccessControlService $access, ProgressService $progress): BookContinueWidget
	{
		$books = $this->createMock(BookService::class);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('imagePath')->willReturn('/apps/bookcheck/img/app-dark.svg');
		$url->method('getAbsoluteURL')->willReturn('http://localhost:8081/apps/bookcheck/img/app-dark.svg');
		$url->method('linkToRouteAbsolute')->willReturnCallback(fn(string $route, array $params = []): string => 'http://localhost:8081/' . $route . (isset($params['bookId']) ? '/' . $params['bookId'] : ''));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn(string $text, array $params = []): string => vsprintf($text, $params));
		return new BookContinueWidget($access, $books, $progress, $url, $l10n);
	}

	public function testDisallowedUserGetsNoItemsAndNoSiblingUi(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('canUseApp')->willReturn(false);
		$progress = $this->createMock(ProgressService::class);
		$progress->expects(self::never())->method('recentForDashboard');

		$items = $this->widget($access, $progress)->getItemsV2('bob');
		self::assertInstanceOf(WidgetItems::class, $items);
		self::assertSame([], $items->getItems());
		self::assertStringContainsString('not available', $items->getEmptyContentMessage());
		self::assertStringNotContainsStringIgnoringCase('assign', $items->getEmptyContentMessage());
	}

	public function testEmptyStateHasOneCta(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('canUseApp')->willReturn(true);
		$progress = $this->createMock(ProgressService::class);
		$progress->method('recentForDashboard')->willReturn([]);

		$items = $this->widget($access, $progress)->getItemsV2('alice');
		self::assertSame([], $items->getItems());
		self::assertSame('Open a book to start reading', $items->getEmptyContentMessage());
		self::assertStringNotContainsStringIgnoringCase('assign', $items->getEmptyContentMessage());
	}

	public function testContinueReadingItemsLinkToTheReader(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('canUseApp')->willReturn(true);
		$progress = $this->createMock(ProgressService::class);
		$progress->method('recentForDashboard')->willReturn([
			['bookId' => 5, 'title' => 'Probe Book', 'percent' => 55.0, 'updatedAt' => 1],
		]);

		$items = $this->widget($access, $progress)->getItemsV2('alice');
		self::assertCount(1, $items->getItems());
		self::assertSame('Probe Book', $items->getItems()[0]->getTitle());
		self::assertSame('55% read', $items->getItems()[0]->getSubtitle());
		self::assertSame('http://localhost:8081/bookcheck.page.reader/5', $items->getItems()[0]->getLink());
	}
}
