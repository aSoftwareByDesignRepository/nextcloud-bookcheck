<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Encryption\IManager as IEncryptionManager;

/**
 * AC-FA-1/2/3/4/5/6/7/8/10/11/12/14: single authority choke point for file content.
 * All file content/bytes access MUST go through this service.
 * Never read by stored path. Never leak existence (uniform NotFoundException).
 */
class FileAccessService {
	/** @var list<string> */
	public const ALLOWED_BOOK_MIMES = [
		'application/epub+zip',
		'application/pdf',
		'application/x-fictionbook+xml',
		'application/x-mobipocket-ebook',
		'application/vnd.amazon.ebook',
		'application/x-cbz',
		'application/x-cbr',
		'application/x-cb7',
		'application/vnd.comicbook+zip',
		'application/vnd.comicbook-rar',
		'application/x-7z-compressed',
		'application/vnd.djvu',
		'image/vnd.djvu',
		'application/x-djvu',
		'application/zip', // cbz/epub sometimes reported as zip; extension check narrows
		'application/octet-stream', // mobi/azw/azw3 often octet-stream
		'text/plain',
		'application/rtf',
		'text/rtf',
	];

	/** @var list<string> */
	public const BOOK_EXTENSIONS = [
		'epub', 'kepub.epub', 'mobi', 'azw3', 'azw', 'fb2', 'fb2.zip',
		'pdf', 'djvu', 'cbz', 'cbr', 'cb7', 'txt', 'rtf',
	];

	/** @var list<string> */
	public const COVER_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

	public const MAX_WALK_DEPTH = 32;

	public function __construct(
		private IRootFolder $rootFolder,
		private IEncryptionManager $encryptionManager,
	) {
	}

	/**
	 * Resolve a readable file for the requesting user. Throws NotFoundException on ANY failure.
	 */
	public function resolveReadableFile(string $userId, int $fileId, bool $requireBookMime = true): File {
		if ($userId === '' || $fileId < 1) {
			throw new NotFoundException();
		}
		$folder = $this->rootFolder->getUserFolder($userId);
		$nodes = $folder->getById($fileId);
		$file = $this->pickReadableFile($nodes);
		if ($file === null || !$file->isReadable()) {
			throw new NotFoundException();
		}
		if ($requireBookMime && !$this->isAllowedBookFile($file->getMimeType(), $file->getName())) {
			throw new NotFoundException();
		}
		return $file;
	}

	/**
	 * Resolve a readable file by id without book-MIME restriction (used for cover extraction source
	 * where caller already validated ownership context) — still enforces mount+readable.
	 */
	public function resolveReadableNodeFile(string $userId, int $fileId): File {
		return $this->resolveReadableFile($userId, $fileId, false);
	}

	public function resolveReadableFolder(string $userId, int $fileId): Folder {
		if ($userId === '' || $fileId < 1) {
			throw new NotFoundException();
		}
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$nodes = $userFolder->getById($fileId);
		foreach ($nodes as $node) {
			if ($node instanceof Folder && $node->isReadable()) {
				return $node;
			}
		}
		throw new NotFoundException();
	}

	/**
	 * AC-FA-12: a write target is resolved like a read target (requester's own
	 * folder, integer id only) and additionally requires update permission.
	 * Missing and read-only folders collapse to the same NotFoundException.
	 */
	public function resolveWritableFolder(string $userId, int $fileId): Folder {
		if ($userId === '' || $fileId < 1) {
			throw new NotFoundException();
		}
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$nodes = $userFolder->getById($fileId);
		foreach ($nodes as $node) {
			if ($node instanceof Folder && $node->isUpdateable()) {
				return $node;
			}
		}
		throw new NotFoundException();
	}

	/** Check without throwing (listing validation). */
	public function isFileAccessible(string $userId, int $fileId, bool $requireBookMime = true): bool {
		try {
			$this->resolveReadableFile($userId, $fileId, $requireBookMime);
			return true;
		} catch (NotFoundException) {
			return false;
		}
	}

	/**
	 * Open a read stream. Caller must fclose in finally.
	 * @return resource
	 */
	public function openReadStream(File $file) {
		$stream = $file->fopen('rb');
		if ($stream === false) {
			throw new NotFoundException();
		}
		return $stream;
	}

	public function mayUseLocalFilePath(File $file): bool {
		if ($this->encryptionManager->isEnabled()) {
			return false;
		}
		try {
			$path = $file->getStorage()->getLocalFile($file->getInternalPath());
			return is_string($path) && $path !== '' && is_file($path) && is_readable($path);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * AC-FA-6: local path fast-path only when storage is local and server-side
	 * encryption is disabled; otherwise null and callers stream via fopen().
	 */
	public function getLocalFilePathIfAllowed(File $file): ?string {
		if (!$this->mayUseLocalFilePath($file)) {
			return null;
		}
		try {
			$path = $file->getStorage()->getLocalFile($file->getInternalPath());
			return is_string($path) && $path !== '' && is_file($path) && is_readable($path) ? $path : null;
		} catch (\Throwable) {
			return null;
		}
	}

	public function isAllowedCoverMime(string $mime): bool {
		return in_array(strtolower(trim($mime)), self::COVER_IMAGE_MIMES, true);
	}

	/**
	 * Run a parser against a local path. Uses the direct path only when
	 * AC-FA-6 permits it (local storage, no encryption); otherwise streams
	 * the file into a 0600 temp copy deleted in finally. This is the only
	 * place a content temp copy is created.
	 *
	 * @template T
	 * @param callable(string):T $fn
	 * @param int $maxBytes hard cap while copying
	 * @return T
	 */
	public function withLocalCopy(File $file, callable $fn, int $maxBytes = 536870912): mixed {
		$local = $this->getLocalFilePathIfAllowed($file);
		if ($local !== null) {
			return $fn($local);
		}

		$size = (int)$file->getSize();
		if ($size > $maxBytes) {
			throw new \RuntimeException('source_too_large');
		}

		$tmp = tempnam(sys_get_temp_dir(), 'bkc-copy-');
		if ($tmp === false) {
			throw new \RuntimeException('temp_unavailable');
		}
		@chmod($tmp, 0600);
		try {
			$source = $this->openReadStream($file);
			$target = fopen($tmp, 'wb');
			if ($target === false) {
				fclose($source);
				throw new \RuntimeException('temp_unwritable');
			}
			try {
				$copied = stream_copy_to_stream($source, $target, $maxBytes + 1);
				fflush($target);
				if ($copied === false || $copied > $maxBytes) {
					throw new \RuntimeException('source_too_large');
				}
			} finally {
				fclose($source);
				fclose($target);
			}
			return $fn($tmp);
		} finally {
			@unlink($tmp);
		}
	}

	public function isAllowedBookFile(string $mimeType, string $name): bool {
		$nameLower = strtolower($name);
		if (str_ends_with($nameLower, '.kepub.epub')) {
			return true;
		}
		$ext = strtolower(pathinfo($nameLower, PATHINFO_EXTENSION));
		$allowedExts = ['epub', 'mobi', 'azw3', 'azw', 'fb2', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7', 'txt', 'rtf'];
		if (in_array($ext, $allowedExts, true)) {
			return true;
		}
		// zip/octet-stream are ambiguous: allow only with known book extension (handled above)
		if (in_array($mimeType, ['application/epub+zip', 'application/pdf', 'application/x-fictionbook+xml', 'application/x-mobipocket-ebook', 'application/vnd.amazon.ebook', 'application/x-cbz', 'application/vnd.comicbook+zip', 'application/vnd.comicbook-rar', 'application/x-cbr', 'application/x-cb7', 'application/x-7z-compressed', 'application/vnd.djvu', 'image/vnd.djvu', 'application/x-djvu', 'application/rtf', 'text/rtf'], true)) {
			return true;
		}
		// text/plain is allowed only for .txt extension (above)
		return false;
	}

	public function normalizeFormat(string $name, string $mimeType): string {
		$lower = strtolower($name);
		if (str_ends_with($lower, '.kepub.epub')) return 'kepub';
		$ext = strtolower(pathinfo($lower, PATHINFO_EXTENSION));
		return match ($ext) {
			'epub' => 'epub',
			'mobi' => 'mobi',
			'azw3' => 'azw3',
			'azw' => 'azw',
			'fb2' => 'fb2',
			'pdf' => 'pdf',
			'djvu' => 'djvu',
			'cbz' => 'cbz',
			'cbr' => 'cbr',
			'cb7' => 'cb7',
			'txt' => 'txt',
			'rtf' => 'rtf',
			default => $ext !== '' ? $ext : 'unknown',
		};
	}

	/** @param list<\OCP\Files\Node> $nodes */
	private function pickReadableFile(array $nodes): ?File {
		foreach ($nodes as $node) {
			if ($node instanceof File && $node->isReadable()) {
				return $node;
			}
		}
		return null;
	}

	public function normalizeLibraryFolderPath(string $userId, string $path): string {
		$path = trim(str_replace('\\', '/', $path));
		if ($path === '' || str_contains($path, '..')) {
			throw new ValidationException('Please choose a valid folder inside your Files.', ['folder' => 'invalid']);
		}
		$filesMarker = '/' . $userId . '/files';
		$pos = stripos($path, $filesMarker);
		if ($pos !== false) {
			$path = substr($path, $pos + strlen($filesMarker)) ?: '/';
		}
		$davMarker = '/remote.php/dav/files/' . $userId;
		if (str_starts_with($path, $davMarker)) {
			$path = substr($path, strlen($davMarker)) ?: '/';
		}
		$path = '/' . trim($path, '/');
		if ($path === '/') {
			throw new ValidationException('Choose a folder inside your Files, not your whole home folder.', ['folder' => 'root_not_allowed']);
		}
		return $path;
	}
}
