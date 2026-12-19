<?php

declare(strict_types=1);

namespace OCA\BookCheck\Dashboard;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\BookService;
use OCA\BookCheck\Service\ProgressService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * FM-19 / AC-19-2/3: "Continue reading" dashboard widget.
 * Access-door scoped; empty state has one CTA. Never renders for disallowed users.
 */
class BookContinueWidget implements IAPIWidgetV2, IIconWidget, IReloadableWidget
{
	public function __construct(
		private AccessControlService $access,
		private BookService $books,
		private ProgressService $progress,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return Application::APP_ID . '-continue';
	}

	public function getTitle(): string
	{
		return $this->l10n->t('Continue reading');
	}

	public function getOrder(): int
	{
		return 10;
	}

	public function getIconClass(): string
	{
		return 'icon-bookcheck';
	}

	public function getIconUrl(): string
	{
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string
	{
		return $this->urlGenerator->linkToRouteAbsolute('bookcheck.page.library');
	}

	public function getReloadInterval(): int
	{
		return 300;
	}

	public function load(): void
	{
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems
	{
		try {
			if ($userId === '' || !$this->access->canUseApp($userId)) {
				return new WidgetItems([], $this->l10n->t('BookCheck is not available for your account.'), '');
			}
			$rows = $this->progress->recentForDashboard($userId, max(1, min(10, $limit)));
		} catch (\Throwable) {
			return new WidgetItems([], '', $this->l10n->t('Continue reading in BookCheck'));
		}
		if ($rows === []) {
			return new WidgetItems([], $this->l10n->t('Open a book to start reading'), '');
		}
		$icon = $this->getIconUrl();
		$items = [];
		foreach ($rows as $row) {
			$percent = $row['percent'] !== null ? (int)round((float)$row['percent']) : 0;
			$items[] = new WidgetItem(
				(string)$row['title'],
				$percent > 0 ? $this->l10n->t('%s%% read', [(string)$percent]) : $this->l10n->t('Reading'),
				$this->urlGenerator->linkToRouteAbsolute('bookcheck.page.reader', ['bookId' => (int)$row['bookId']]),
				$icon,
				sinceId: 'progress-' . $row['bookId'],
			);
		}
		return new WidgetItems($items, '', $this->l10n->t('%s in progress', [(string)count($items)]));
	}
}
