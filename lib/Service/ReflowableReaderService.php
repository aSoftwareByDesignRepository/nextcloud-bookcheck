<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;

/**
 * Routes the chapter-based reader endpoints to the format's implementation.
 * Every implementation re-resolves the file for the requesting user itself, so
 * this router can never widen access by choosing a service.
 */
class ReflowableReaderService implements ReflowableReader
{
	public function __construct(
		private BookService $books,
		private EpubReaderService $epub,
		private Fb2ReaderService $fb2,
		private MobiReaderService $mobi,
	) {
	}

	public function toc(string $userId, int $bookId): array
	{
		return $this->reader($userId, $bookId)->toc($userId, $bookId);
	}

	public function chapter(
		string $userId,
		int $bookId,
		string $href,
		string $theme = 'light',
		int $fontSize = 18,
		float $lineHeight = 1.6,
		string $fontFamily = 'serif',
		bool $justify = false,
	): array {
		return $this->reader($userId, $bookId)->chapter($userId, $bookId, $href, $theme, $fontSize, $lineHeight, $fontFamily, $justify);
	}

	private function reader(string $userId, int $bookId): ReflowableReader
	{
		$format = strtolower((string)$this->books->getBook($userId, $bookId)['format']);
		if (in_array($format, ['epub', 'kepub'], true)) {
			return $this->epub;
		}
		if ($format === 'fb2') {
			return $this->fb2;
		}
		if (in_array($format, MobiReaderService::FORMATS, true)) {
			return $this->mobi;
		}
		throw new NotFoundException();
	}
}
