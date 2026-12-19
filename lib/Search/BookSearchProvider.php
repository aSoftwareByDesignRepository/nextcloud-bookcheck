<?php

declare(strict_types=1);

namespace OCA\BookCheck\Search;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Service\BookService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * FM-19 / AC-19-1: unified search over the requester's own accessible books.
 * Results are per-user index rows; opening one still enforces file access.
 */
class BookSearchProvider implements IProvider
{
	public function __construct(
		private BookService $books,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return Application::APP_ID;
	}

	public function getName(): string
	{
		return $this->l10n->t('Books');
	}

	public function getOrder(string $route, array $routeParameters): ?int
	{
		return $route === 'bookcheck.page.index' ? null : 30;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult
	{
		$term = trim($query->getTerm());
		if ($term === '') {
			return SearchResult::complete($this->getName(), []);
		}
		$books = $this->books->listBooks($user->getUID(), null, $term, min(25, max(1, $query->getLimit())), 0);
		$entries = [];
		foreach ($books as $book) {
			$authors = implode(', ', array_map('strval', $book['authors']));
			$entries[] = new SearchResultEntry(
				$this->urlGenerator->linkToRouteAbsolute('bookcheck.api.cover', ['bookId' => (int)$book['id']]),
				(string)$book['title'],
				$authors !== '' ? $authors : $this->l10n->t('Book'),
				$this->urlGenerator->linkToRouteAbsolute('bookcheck.page.book', ['bookId' => (int)$book['id']]),
				'',
				false,
			);
		}
		return SearchResult::complete($this->getName(), $entries);
	}
}
