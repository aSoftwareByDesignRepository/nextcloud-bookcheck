<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Util\Fb2Document;

/**
 * FM-05: FictionBook 2 reading path. Same chapter contract as the EPUB reader;
 * the document is parsed with no network and rendered in a script-less
 * sandboxed iframe.
 */
class Fb2ReaderService implements ReflowableReader
{
	public function __construct(
		private BookService $books,
		private FileAccessService $files,
		private ChapterSanitizer $sanitizer,
	) {
	}

	public function toc(string $userId, int $bookId): array
	{
		$toc = [];
		foreach ($this->document($userId, $bookId)->toc() as $index => $entry) {
			$toc[] = [
				'href' => $entry['href'],
				'label' => $entry['label'],
				'level' => (int)$entry['level'],
				'spineIndex' => $index,
			];
		}
		return $toc;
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
		$document = $this->document($userId, $bookId);
		try {
			$chapter = $document->chapter($href);
		} catch (\InvalidArgumentException) {
			throw new NotFoundException();
		}
		$chapter['html'] = $this->sanitizer->sanitize(
			$chapter['html'],
			static function (string $src) use ($document): ?array {
				if (!str_starts_with($src, 'fb2-image-')) {
					return null;
				}
				return $document->image(substr($src, strlen('fb2-image-')));
			},
			$theme,
			$fontSize,
			$lineHeight,
			$fontFamily,
			$justify,
		);
		return $chapter;
	}

	private function document(string $userId, int $bookId): Fb2Document
	{
		[$book, $file] = $this->books->resolveReadableBookFile($userId, $bookId);
		if (strtolower((string)$book['format']) !== 'fb2') {
			throw new NotFoundException();
		}
		try {
			$xml = $this->files->withLocalCopy(
				$file,
				static fn(string $path): string|false => file_get_contents($path, false, null, 0, Fb2Document::MAX_FILE_BYTES + 1),
				Fb2Document::MAX_FILE_BYTES,
			);
		} catch (\RuntimeException) {
			throw new ValidationException('This book is too large to open in the web reader. Download it instead.', ['format' => 'too_large']);
		}
		if (!is_string($xml) || $xml === '') {
			throw new NotFoundException();
		}
		try {
			return Fb2Document::open($xml);
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException($this->message($e->getMessage()), ['format' => $e->getMessage()]);
		}
	}

	private function message(string $reason): string
	{
		return match ($reason) {
			'too_large' => 'This book is too large to open in the web reader. Download it instead.',
			'entity_unsafe' => 'This book uses an unsupported XML structure. Download it and open it in your e-reader.',
			default => 'This FB2 book could not be read. Download it and open it in your e-reader.',
		};
	}
}
