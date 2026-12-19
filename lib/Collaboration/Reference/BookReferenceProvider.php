<?php

declare(strict_types=1);

namespace OCA\BookCheck\Collaboration\Reference;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Service\BookService;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * FM-19 / AC-19-4: BookCheck book URLs pasted into Talk/Text/Collectives.
 * Inaccessible books resolve to a generic unavailable state: no title,
 * author or cover ever leaks.
 */
class BookReferenceProvider implements IReferenceProvider
{
	private const PATTERN = '#/apps/bookcheck/book/(\d+)/?(?:[?\#].*)?$#';

	public function __construct(
		private BookService $books,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
	) {
	}

	public function matchReference(string $referenceText): bool
	{
		return $this->bookIdFrom($referenceText) !== null;
	}

	public function resolveReference(string $referenceText): ?IReference
	{
		$bookId = $this->bookIdFrom($referenceText);
		if ($bookId === null) {
			return null;
		}
		$reference = new Reference($referenceText);
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '') {
			$reference->setAccessible(false);
			$reference->setTitle('BookCheck');
			return $reference;
		}
		try {
			$book = $this->books->getBook($uid, $bookId);
		} catch (NotFoundException) {
			$reference->setAccessible(false);
			$reference->setTitle('BookCheck');
			return $reference;
		}
		$authors = implode(', ', array_map('strval', $book['authors']));
		$reference->setAccessible(true);
		$reference->setTitle((string)$book['title']);
		$reference->setDescription($authors !== '' ? $authors : null);
		$reference->setUrl($this->urlGenerator->linkToRouteAbsolute('bookcheck.page.book', ['bookId' => $bookId]));
		$reference->setImageUrl($this->urlGenerator->linkToRouteAbsolute('bookcheck.api.cover', ['bookId' => $bookId]));
		return $reference;
	}

	public function getCachePrefix(string $referenceId): string
	{
		return 'bookcheck-' . $referenceId;
	}

	public function getCacheKey(string $referenceId): ?string
	{
		// Access differs per user: never share cached reference metadata.
		return $this->userSession->getUser()?->getUID() ?? 'anonymous';
	}

	private function bookIdFrom(string $referenceText): ?int
	{
		if (preg_match(self::PATTERN, $referenceText, $m) !== 1) {
			return null;
		}
		$bookId = (int)$m[1];
		return $bookId > 0 ? $bookId : null;
	}
}
