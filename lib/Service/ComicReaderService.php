<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Util\BookMetadataExtractor;
use OCA\BookCheck\Util\SevenZipComicArchive;
use OCP\Files\File;
use ZipArchive;

/**
 * FM-06 / AC-06-2/5: comic pager for CBZ (ZipArchive) and, when the server has
 * an optional 7z binary, CBR/CB7 (SevenZipComicArchive). Pages are read from
 * the archive on demand through FileAccessService; nothing is extracted to
 * persistent disk.
 */
class ComicReaderService
{
	public const MAX_PAGES = 5000;
	public const MAX_PAGE_BYTES = 20 * 1024 * 1024;

	/** @var list<string> */
	private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

	public function __construct(
		private BookService $books,
		private FileAccessService $files,
		private SevenZipComicArchive $sevenZip,
	) {
	}

	/**
	 * @return list<array{index:int,name:string,size:int}>
	 */
	public function pages(string $userId, int $bookId): array
	{
		$this->assertComic($userId, $bookId, $book, $file);
		return $this->pageList($file, strtolower((string)$book['format']));
	}

	/**
	 * @return array{bytes:string,mime:string,name:string}
	 */
	public function page(string $userId, int $bookId, int $index): array
	{
		$this->assertComic($userId, $bookId, $book, $file);
		$format = strtolower((string)$book['format']);
		$pages = $this->pageList($file, $format);
		if (!isset($pages[$index])) {
			throw new NotFoundException();
		}
		$name = $pages[$index]['name'];

		$bytes = $this->files->withLocalCopy($file, function (string $path) use ($name, $format): ?string {
			if ($format !== 'cbz') {
				return $this->sevenZip->read($path, $name, self::MAX_PAGE_BYTES);
			}
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::RDONLY) !== true) {
				return null;
			}
			try {
				$stat = $zip->statName($name);
				if ($stat === false || (int)($stat['size'] ?? 0) > self::MAX_PAGE_BYTES) {
					return null;
				}
				$data = $zip->getFromName($name);
				return is_string($data) ? $data : null;
			} finally {
				$zip->close();
			}
		}, 2 * 1024 * 1024 * 1024);

		if ($bytes === null) {
			throw new NotFoundException();
		}
		return ['bytes' => $bytes, 'mime' => $this->imageMime($bytes, $name), 'name' => $name];
	}

	/**
	 * @param array<string,mixed> $book
	 */
	private function assertComic(string $userId, int $bookId, ?array &$book, ?File &$file): void
	{
		$book = $this->books->getBook($userId, $bookId);
		$format = strtolower((string)$book['format']);
		if (!in_array($format, ['cbz', 'cbr', 'cb7'], true)) {
			throw new NotFoundException();
		}
		$file = $this->files->resolveReadableFile($userId, (int)$book['fileId'], true);
	}

	/**
	 * @return list<array{index:int,name:string,size:int}>
	 */
	private function pageList(File $file, string $format): array
	{
		$names = $this->files->withLocalCopy($file, function (string $path) use ($format): array {
			$raw = $format === 'cbz' ? $this->zipEntries($path) : ($this->sevenZip->entries($path) ?? []);
			$extractor = new BookMetadataExtractor();
			$names = [];
			$total = 0;
			foreach ($raw as $entry) {
				$name = (string)$entry['name'];
				if (!$extractor->isSafeArchivePath($name)) {
					continue;
				}
				// Never a dead page: entries the extractor refuses are not listed.
				if (str_starts_with($name, '@') || str_starts_with($name, '-')) {
					continue;
				}
				$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
				if (!in_array($ext, self::IMAGE_EXTENSIONS, true)) {
					continue;
				}
				$size = (int)$entry['size'];
				if ($size > self::MAX_PAGE_BYTES) {
					continue;
				}
				$total += $size;
				if ($total > BookMetadataExtractor::MAX_ARCHIVE_UNCOMPRESSED) {
					break;
				}
				$names[] = ['name' => $name, 'size' => $size];
			}
			usort($names, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
			return array_slice($names, 0, self::MAX_PAGES);
		}, 2 * 1024 * 1024 * 1024);

		$out = [];
		foreach ($names as $index => $page) {
			$out[] = ['index' => $index, 'name' => $page['name'], 'size' => $page['size']];
		}
		return $out;
	}

	/** @return list<array{name:string,size:int}> */
	private function zipEntries(string $path): array
	{
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			return [];
		}
		try {
			if ($zip->numFiles > BookMetadataExtractor::MAX_ARCHIVE_ENTRIES) {
				return [];
			}
			$entries = [];
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				if ($stat === false) {
					continue;
				}
				$entries[] = ['name' => (string)$stat['name'], 'size' => (int)($stat['size'] ?? 0)];
			}
			return $entries;
		} finally {
			$zip->close();
		}
	}

	private function imageMime(string $bytes, string $name): string
	{
		if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
			return 'image/jpeg';
		}
		if (str_starts_with($bytes, "\x89PNG")) {
			return 'image/png';
		}
		if (str_starts_with($bytes, 'GIF8')) {
			return 'image/gif';
		}
		if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
			return 'image/webp';
		}
		return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png',
			'gif' => 'image/gif',
			'webp' => 'image/webp',
			default => 'application/octet-stream',
		};
	}
}
