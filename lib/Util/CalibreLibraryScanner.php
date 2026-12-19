<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-03 / AC-03-6/8/10 / NN-16: inventory a Calibre-managed library folder.
 *
 * Read-only: lists book folders, sidecars and supported format files; never
 * creates, renames, moves or deletes anything inside the Calibre library.
 * Bounded depth and item count for large libraries.
 */
final class CalibreLibraryScanner
{
	public const MAX_DEPTH = 4;
	public const MAX_BOOKS = 5000;

	/** Formats BookCheck can index. */
	public const SUPPORTED_FORMATS = ['epub', 'kepub', 'mobi', 'azw3', 'azw', 'fb2', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7', 'txt', 'rtf'];

	/** Calibre data files that are never book formats. */
	private const IGNORED_FILES = ['metadata.db', 'metadata_db_prefs_backup.json', 'cover.jpg', 'cover.png', 'metadata.opf', '.DS_Store'];

	/**
	 * @return array{
	 *   books:list<array{folder:string,calibreId:?int,opf:?string,cover:?string,formats:list<string>}>,
	 *   skipped:list<array{folder:string,reason:string}>,
	 *   total:int
	 * }
	 * @throws \InvalidArgumentException when the path is not a readable directory
	 */
	public function scan(string $libraryPath, int $maxBooks = self::MAX_BOOKS): array
	{
		$libraryPath = rtrim($libraryPath, '/');
		if ($libraryPath === '' || !is_dir($libraryPath) || !is_readable($libraryPath)) {
			throw new \InvalidArgumentException('library_invalid');
		}
		$maxBooks = max(1, min(self::MAX_BOOKS, $maxBooks));
		$books = [];
		$skipped = [];
		$this->walk($libraryPath, $libraryPath, 0, $maxBooks, $books, $skipped);
		usort($books, static fn(array $a, array $b): int => strnatcasecmp($a['folder'], $b['folder']));
		return ['books' => $books, 'skipped' => $skipped, 'total' => count($books)];
	}

	/**
	 * @param list<array{folder:string,calibreId:?int,opf:?string,cover:?string,formats:list<string>}> $books
	 * @param list<array{folder:string,reason:string}> $skipped
	 */
	private function walk(string $libraryRoot, string $dir, int $depth, int $maxBooks, array &$books, array &$skipped): void
	{
		if ($depth > self::MAX_DEPTH || count($books) >= $maxBooks) {
			return;
		}
		$entries = @scandir($dir);
		if ($entries === false) {
			$skipped[] = ['folder' => $this->relative($libraryRoot, $dir), 'reason' => 'unreadable_folder'];
			return;
		}

		$opf = null;
		$cover = null;
		$formats = [];
		$otherFiles = [];
		$subdirs = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $dir . '/' . $entry;
			if (is_dir($path)) {
				$subdirs[] = $path;
				continue;
			}
			if (!is_file($path)) {
				continue;
			}
			$lower = strtolower($entry);
			$ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
			if ($lower === 'metadata.opf') {
				$opf = $entry;
			} elseif (in_array($lower, ['cover.jpg', 'cover.png'], true)) {
				$cover = $entry;
			} elseif (in_array($ext, self::SUPPORTED_FORMATS, true)) {
				$formats[] = $entry;
			} elseif (!in_array($lower, self::IGNORED_FILES, true)) {
				$otherFiles[] = $entry;
			}
		}

		if ($opf !== null || $formats !== []) {
			if ($formats === []) {
				$skipped[] = ['folder' => $this->relative($libraryRoot, $dir), 'reason' => 'no_supported_format'];
			} else {
				sort($formats, SORT_NATURAL | SORT_FLAG_CASE);
				$books[] = [
					'folder' => $this->relative($libraryRoot, $dir),
					'calibreId' => $this->calibreIdFromFolder(basename($dir)),
					'opf' => $opf,
					'cover' => $cover,
					'formats' => $formats,
				];
			}
		} elseif ($otherFiles !== []) {
			$skipped[] = ['folder' => $this->relative($libraryRoot, $dir), 'reason' => 'unsupported_files'];
		}

		foreach ($subdirs as $subdir) {
			$this->walk($libraryRoot, $subdir, $depth + 1, $maxBooks, $books, $skipped);
		}
	}

	public function calibreIdFromFolder(string $folderName): ?int
	{
		if (preg_match('/\((\d+)\)\s*$/', $folderName, $m) === 1) {
			return (int)$m[1];
		}
		return null;
	}

	private function relative(string $root, string $path): string
	{
		$rel = ltrim(substr($path, strlen($root)), '/');
		return $rel === '' ? '.' : $rel;
	}
}
