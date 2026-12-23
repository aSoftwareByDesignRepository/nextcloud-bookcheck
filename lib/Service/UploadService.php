<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCP\Files\Folder;
use Psr\Log\LoggerInterface;

/**
 * FM-03/FM-25 upload path: writes book files into a Nextcloud Files folder the
 * requesting user can write to. Files stay the master; BookCheck only indexes
 * them afterwards.
 *
 * Hardening (AC-FA-12, INV-5, TM-14):
 * - destination is an integer file id resolved through FileAccessService with
 *   update permission; missing and read-only collapse to 404;
 * - only known book extensions with a matching magic signature are accepted;
 * - client-supplied folder paths are re-serialized segment by segment
 *   (no `.`/`..`, no separators, no control/bidi characters, bounded depth);
 * - filenames are normalized, length-bounded and never overwrite an existing
 *   file;
 * - the stream is copied with the upload cap, never buffered whole.
 */
class UploadService
{
	public const DEFAULT_MAX_UPLOAD_MB = 4096;
	public const MAX_NAME_LENGTH = 180;
	public const MAX_RELATIVE_DEPTH = 10;
	public const MAX_SEGMENT_LENGTH = 120;

	/** @var array<string,list<string>> extension => accepted magic families */
	private const MAGIC = [
		'pdf' => ['pdf'],
		'epub' => ['zip', 'xml'],
		'kepub' => ['zip', 'xml'],
		'cbz' => ['zip'],
		'fb2' => ['xml', 'zip'],
		'mobi' => ['mobi'],
		'azw' => ['mobi'],
		'azw3' => ['mobi'],
		'djvu' => ['djvu'],
		'cbr' => ['rar'],
		'cb7' => ['7z'],
		'txt' => ['text'],
		'rtf' => ['text'],
	];

	public function __construct(
		private FileAccessService $files,
		private SettingsService $settings,
		private AuditService $audit,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $upload
	 * @return array{name:string,fileId:int,size:int}
	 */
	public function upload(string $userId, int $destinationFileId, array $upload, string $relativePath = ''): array
	{
		$destination = $this->files->resolveWritableFolder($userId, $destinationFileId);

		$error = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
		if ($error !== UPLOAD_ERR_OK) {
			throw new ValidationException($this->uploadErrorMessage($error), ['file' => 'invalid']);
		}
		$tmp = (string)($upload['tmp_name'] ?? '');
		if ($tmp === '' || !is_uploaded_file($tmp)) {
			throw new ValidationException('The upload could not be read. Try again.', ['file' => 'invalid']);
		}
		$size = (int)filesize($tmp);
		$max = $this->maxUploadBytes();
		if ($size < 1 || $size > $max) {
			throw new ValidationException('This file is too large (limit ' . $this->humanBytes($max) . ').', ['file' => 'too_large']);
		}

		$name = $this->normalizeFilename((string)($upload['name'] ?? ''));
		$extension = $this->extension($name);
		if ($extension === '' || !isset(self::MAGIC[$extension])) {
			throw new ValidationException('This file type is not supported. Use EPUB, PDF, FB2, MOBI, AZW, AZW3, DjVu, CBZ, CBR, CB7, TXT or RTF.', ['file' => 'type']);
		}
		if (!$this->magicMatches($tmp, $extension)) {
			throw new ValidationException('The file content does not match its extension. It was not uploaded.', ['file' => 'type']);
		}

		$folder = $this->ensureFolder($destination, $this->relativeSegments($relativePath));
		$unique = $this->uniqueName($folder, $name);

		$target = null;
		try {
			$target = $folder->newFile($unique);
			$in = @fopen($tmp, 'rb');
			if ($in === false) {
				throw new \RuntimeException('upload_write_failed');
			}
			// putContent(resource) streams through the Files view, which updates
			// the file cache and closes the source stream itself (2026-12-17 bug:
			// fopen('wb') leaves oc_filecache.size at 0).
			$target->putContent($in);
			$written = (int)$target->getSize();
			if ($written !== $size) {
				throw new \RuntimeException('upload_write_failed');
			}
		} catch (\Throwable $e) {
			if ($target !== null) {
				try { $target->delete(); } catch (\Throwable $cleanupError) {
					// best-effort: the upload error is rethrown; a leftover partial
					// file is logged so an operator can clean it up.
					$this->logger->debug('BookCheck upload cleanup failed', ['errorClass' => $cleanupError::class]);
				}
			}
			throw $e;
		}

		$fileId = (int)$target->getId();
		$this->audit->log($userId, 'book.uploaded', 'file', (string)$fileId, ['extension' => $extension, 'size' => $written]);
		return ['name' => $target->getName(), 'fileId' => $fileId, 'size' => $written];
	}

	/**
	 * @param list<string> $segments already validated
	 */
	private function ensureFolder(Folder $base, array $segments): Folder {
		$folder = $base;
		foreach ($segments as $segment) {
			if ($folder->nodeExists($segment)) {
				$node = $folder->get($segment);
				if (!$node instanceof Folder || !$node->isUpdateable()) {
					throw new NotFoundException();
				}
				$folder = $node;
				continue;
			}
			try {
				$folder = $folder->newFolder($segment);
			} catch (\Throwable) {
				// Concurrent creation: reuse the winner if it is a writable folder.
				$node = $folder->get($segment);
				if (!$node instanceof Folder || !$node->isUpdateable()) {
					throw new NotFoundException();
				}
				$folder = $node;
			}
		}
		return $folder;
	}

	/**
	 * Re-serialize a client folder path. Any traversal attempt rejects the
	 * whole upload instead of being silently flattened.
	 *
	 * @return list<string>
	 */
	public function relativeSegments(string $relativePath): array {
		$relativePath = str_replace('\\', '/', trim($relativePath));
		if ($relativePath === '') {
			return [];
		}
		$segments = [];
		foreach (explode('/', $relativePath) as $raw) {
			if ($raw === '' || $raw === '.') {
				continue;
			}
			if ($raw === '..') {
				throw new ValidationException('The folder path is not valid.', ['file' => 'path']);
			}
			$segment = $this->cleanSegment($raw);
			if ($segment === '') {
				continue;
			}
			$segments[] = $segment;
			if (count($segments) > self::MAX_RELATIVE_DEPTH) {
				throw new ValidationException('The folder path is too deep.', ['file' => 'path']);
			}
		}
		return $segments;
	}

	private function cleanSegment(string $raw): string {
		$raw = $this->stripUnsafe($raw);
		$raw = trim($raw, " .\t");
		return mb_substr($raw, 0, self::MAX_SEGMENT_LENGTH);
	}

	public function normalizeFilename(string $name): string {
		$name = str_replace(['/', '\\'], ' ', $name);
		$name = $this->stripUnsafe($name);
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
		$name = trim($name, " .\t");
		if ($name === '') {
			return '';
		}
		[$base, $suffix] = $this->splitSuffix($name);
		$base = mb_substr($base, 0, self::MAX_NAME_LENGTH - strlen($suffix));
		$base = trim($base, " .\t");
		if ($base === '') {
			$base = 'book';
		}
		return $base . $suffix;
	}

	/**
	 * Physical suffix (kept intact for double extensions) and base.
	 *
	 * @return array{0:string,1:string}
	 */
	private function splitSuffix(string $name): array {
		if (str_ends_with(strtolower($name), '.kepub.epub')) {
			return [substr($name, 0, -strlen('.kepub.epub')), '.kepub.epub'];
		}
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		if ($extension === '') {
			return [$name, ''];
		}
		return [substr($name, 0, -(strlen($extension) + 1)), '.' . $extension];
	}

	/** Strip path separators, control characters and bidi overrides. */
	private function stripUnsafe(string $value): string {
		$value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
		$value = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '', $value) ?? '';
		return $value;
	}

	private function extension(string $name): string {
		$lower = strtolower($name);
		if (str_ends_with($lower, '.kepub.epub')) {
			return 'kepub';
		}
		return strtolower(pathinfo($lower, PATHINFO_EXTENSION));
	}

	private function uniqueName(Folder $folder, string $name): string {
		if (!$folder->nodeExists($name)) {
			return $name;
		}
		[$base, $suffix] = $this->splitSuffix($name);
		for ($i = 2; $i < 100; $i++) {
			$candidate = $base . ' (' . $i . ')' . $suffix;
			if (!$folder->nodeExists($candidate)) {
				return $candidate;
			}
		}
		throw new ValidationException('Too many files with this name in the destination folder.', ['file' => 'conflict']);
	}

	private function magicMatches(string $tmp, string $extension): bool {
		$head = (string)file_get_contents($tmp, false, null, 0, 128);
		$families = self::MAGIC[$extension] ?? [];
		$actual = $this->magicFamily($head);
		return $actual !== null && in_array($actual, $families, true);
	}

	private function magicFamily(string $head): ?string {
		if (str_starts_with($head, '%PDF')) {
			return 'pdf';
		}
		if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) {
			return 'zip';
		}
		if (str_starts_with($head, 'Rar!')) {
			return 'rar';
		}
		if (str_starts_with($head, "7z\xBC\xAF\x27\x1C")) {
			return '7z';
		}
		if (str_starts_with($head, 'AT&TFORM')) {
			return 'djvu';
		}
		if (strlen($head) >= 68 && substr($head, 60, 8) === 'BOOKMOBI') {
			return 'mobi';
		}
		$trimmed = ltrim(str_replace("\xEF\xBB\xBF", '', $head));
		if (str_starts_with($trimmed, '<')) {
			return 'xml';
		}
		if ($trimmed !== '' && preg_match('/^[\x09\x0A\x0D\x20-\x7E\x80-\xFF]/', $trimmed) === 1) {
			return 'text';
		}
		return null;
	}

	public function maxUploadBytes(): int {
		$configured = (int)$this->settings->getString('upload_max_mb', (string)self::DEFAULT_MAX_UPLOAD_MB) * 1024 * 1024;
		$configured = $configured > 0 ? $configured : self::DEFAULT_MAX_UPLOAD_MB * 1024 * 1024;
		foreach (['upload_max_filesize', 'post_max_size'] as $key) {
			$ini = $this->iniBytes((string)ini_get($key));
			if ($ini > 0) {
				$configured = min($configured, $ini);
			}
		}
		return $configured;
	}

	private function iniBytes(string $value): int {
		$value = trim($value);
		if ($value === '') {
			return 0;
		}
		$unit = strtolower(substr($value, -1));
		$number = (int)$value;
		return match ($unit) {
			'g' => $number * 1024 * 1024 * 1024,
			'm' => $number * 1024 * 1024,
			'k' => $number * 1024,
			default => $number,
		};
	}

	private function humanBytes(int $bytes): string {
		if ($bytes >= 1024 * 1024 * 1024) {
			return round($bytes / (1024 * 1024 * 1024), 1) . ' GB';
		}
		return max(1, (int)round($bytes / (1024 * 1024))) . ' MB';
	}

	private function uploadErrorMessage(int $error): string {
		return match ($error) {
			UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'This file is too large for this server.',
			UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
			UPLOAD_ERR_NO_FILE => 'Choose a file first.',
			default => 'The upload failed. Try again.',
		};
	}
}
