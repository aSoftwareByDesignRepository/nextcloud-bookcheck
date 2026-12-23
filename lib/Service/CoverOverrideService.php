<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use Psr\Log\LoggerInterface;

/**
 * FM-04: per-user custom cover overrides.
 *
 * Stored in appdata under a hash of (user, book) so a user id can never become
 * a path segment and one user's override never changes another user's cover.
 * Overrides are user metadata, not book bytes; the book file stays untouched.
 */
class CoverOverrideService {
	public const DIR = 'cover-overrides';
	public const MAX_BYTES = 5 * 1024 * 1024;

	/** @var array<string,string> mime => extension */
	public const MIMES = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/webp' => 'webp',
		'image/gif' => 'gif',
	];

	public function __construct(
		private IAppData $appData,
		private LoggerInterface $logger,
	) {
	}

	public static function baseName(string $userId, int $bookId): string {
		return substr(hash('sha256', $userId . '|' . $bookId), 0, 40);
	}

	public static function extensionForMime(string $mime): ?string {
		return self::MIMES[strtolower(trim($mime))] ?? null;
	}

	/** @return array{bytes:string,mime:string}|null */
	public function get(string $userId, int $bookId): ?array {
		$folder = $this->folder(false);
		if ($folder === null) {
			return null;
		}
		$base = self::baseName($userId, $bookId);
		foreach (self::MIMES as $mime => $ext) {
			$name = $base . '.' . $ext;
			try {
				if (!$folder->fileExists($name)) {
					continue;
				}
				$file = $folder->getFile($name);
				if ((int)$file->getSize() > self::MAX_BYTES) {
					continue;
				}
				return ['bytes' => $file->getContent(), 'mime' => $mime];
			} catch (\Throwable $e) {
				$this->logger->warning('BookCheck cover override unreadable', ['errorClass' => $e::class]);
				return null;
			}
		}
		return null;
	}

	public function has(string $userId, int $bookId): bool {
		return $this->get($userId, $bookId) !== null;
	}

	/**
	 * @throws \InvalidArgumentException on unsupported mime or oversize payload
	 */
	public function set(string $userId, int $bookId, string $bytes, string $mime): void {
		$ext = self::extensionForMime($mime);
		if ($ext === null) {
			throw new \InvalidArgumentException('mime');
		}
		if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
			throw new \InvalidArgumentException('size');
		}
		$folder = $this->folder(true);
		if ($folder === null) {
			throw new \RuntimeException('storage');
		}
		$this->delete($userId, $bookId);
		$folder->newFile(self::baseName($userId, $bookId) . '.' . $ext, $bytes);
	}

	public function delete(string $userId, int $bookId): void {
		$folder = $this->folder(false);
		if ($folder === null) {
			return;
		}
		$base = self::baseName($userId, $bookId);
		// best-effort: stale cover variants are secondary; a failed delete is
		// logged and retried by the next override save.
		foreach (self::MIMES as $ext) {
			$name = $base . '.' . $ext;
			try {
				if ($folder->fileExists($name)) {
					$folder->getFile($name)->delete();
				}
			} catch (\Throwable $e) {
				// best-effort: stale cover variants are secondary; a failed
				// delete is logged and retried by the next override save.
				$this->logger->warning('BookCheck cover override delete failed', ['errorClass' => $e::class]);
			}
		}
	}

	private function folder(bool $create): ?ISimpleFolder {
		try {
			return $this->appData->getFolder(self::DIR);
		} catch (\Throwable) {
			if (!$create) {
				return null;
			}
			try {
				return $this->appData->newFolder(self::DIR);
			} catch (\Throwable $e) {
				$this->logger->warning('BookCheck cover override folder unavailable', ['errorClass' => $e::class]);
				return null;
			}
		}
	}
}
