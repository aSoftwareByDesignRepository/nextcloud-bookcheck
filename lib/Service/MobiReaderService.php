<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Util\MobiDocument;

/**
 * FM-05: MOBI/AZW (Mobipocket KF7) reading path through the same sanitized
 * chapter contract as EPUB. DRM-encrypted and KF8-only files are refused with
 * an honest, human reason instead of rendering garbage.
 */
class MobiReaderService implements ReflowableReader
{
	public const FORMATS = ['mobi', 'azw'];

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
				if (!str_starts_with($src, 'mobi-image-')) {
					return null;
				}
				$index = (int)substr($src, strlen('mobi-image-'));
				return $index > 0 ? $document->image($index) : null;
			},
			$theme,
			$fontSize,
			$lineHeight,
			$fontFamily,
			$justify,
		);
		return $chapter;
	}

	private function document(string $userId, int $bookId): MobiDocument
	{
		[$book, $file] = $this->books->resolveReadableBookFile($userId, $bookId);
		if (!in_array(strtolower((string)$book['format']), self::FORMATS, true)) {
			throw new NotFoundException();
		}
		try {
			$bytes = $this->files->withLocalCopy(
				$file,
				static fn(string $path): string|false => file_get_contents($path, false, null, 0, MobiDocument::MAX_FILE_BYTES + 1),
				MobiDocument::MAX_FILE_BYTES,
			);
		} catch (\RuntimeException) {
			throw new ValidationException('This book is too large to open in the web reader. Download it instead.', ['format' => 'too_large']);
		}
		if (!is_string($bytes) || $bytes === '') {
			throw new NotFoundException();
		}
		try {
			return MobiDocument::open($bytes);
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException($this->message($e->getMessage()), ['format' => $e->getMessage()]);
		}
	}

	private function message(string $reason): string
	{
		return match ($reason) {
			'drm' => 'This book is protected by DRM and cannot be opened in BookCheck. Download it and use your e-reader app.',
			'kf8_unsupported' => 'This AZW3/KF8 book is not supported by the web reader yet. Download it and open it in your e-reader.',
			'compression_unsupported' => 'This book uses a compression the web reader cannot decode yet. Download it and open it in your e-reader.',
			'too_large' => 'This book is too large to open in the web reader. Download it instead.',
			default => 'This book could not be read by the web reader. Download it and open it in your e-reader.',
		};
	}
}
