<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Util\BookMetadataExtractor;
use OCA\BookCheck\Util\IdentifierNormalizer;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-02/FM-04 + AC-FA-6/AC-FA-11: resolves one accessible file, extracts
 * bounded embedded metadata and caches covers in appdata keyed
 * `(file_id, etag)`.
 *
 * The source file is the only master: covers are rebuildable caches and are
 * always served after the caller re-resolved the source through
 * FileAccessService.
 */
class MetadataExtractionService
{
	public const MAX_SOURCE_BYTES = 512 * 1024 * 1024; // metadata parse cap
	/** Bump when extraction gains fields so cached rows re-extract. */
	public const EXTRACT_VERSION = 2;
	public const COVER_DIR = 'covers';

	/** @var array<string, ISimpleFolder|null> */
	private array $folders = [];

	public function __construct(
		private FileAccessService $files,
		private BookMetadataExtractor $extractor,
		private IdentifierNormalizer $identifiers,
		private IAppData $appData,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{
	 *   title:string,subtitle:?string,authors:list<string>,language:?string,
	 *   publisher:?string,publishedYear:?int,description:?string,
	 *   identifiers:list<array<string,mixed>>,canonicalIsbn13:?string,identifierConflict:bool,
	 *   series:?string,seriesIndex:?float,pageCount:?int,subjects:list<string>,
	 *   coverCached:bool,coverMime:?string,errors:list<string>
	 * }
	 */
	public function extract(string $userId, File $file, string $format): array
	{
		$fallback = $this->titleFromName($file->getName());
		$raw = null;
		try {
			$raw = $this->files->withLocalCopy($file, function (string $path) use ($format, $fallback): array {
				return $this->extractor->extractFromPath($path, $format, $fallback);
			}, self::MAX_SOURCE_BYTES);
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck metadata extraction failed', [
				'fileId' => $file->getId(),
				'errorClass' => $e::class,
			]);
			$raw = null;
		}

		if ($raw === null) {
			return [
				'title' => $fallback,
				'subtitle' => null,
				'authors' => [],
				'language' => null,
				'publisher' => null,
				'publishedYear' => null,
				'description' => null,
				'identifiers' => [],
				'canonicalIsbn13' => null,
				'identifierConflict' => false,
				'series' => null,
				'seriesIndex' => null,
				'pageCount' => null,
				'subjects' => [],
				'coverCached' => false,
				'coverMime' => null,
				'errors' => ['metadata_error'],
			];
		}

		$records = [];
		foreach ($raw['identifiers'] as $identifier) {
			$records[] = $this->identifiers->normalize(
				(string)$identifier['type'],
				(string)$identifier['rawValue'],
				(string)$identifier['provenance'],
			);
		}
		// Filename identifiers are the lowest-confidence source: only when the
		// embedded metadata produced none, and only for explicit/valid tokens.
		if ($records === []) {
			foreach ($this->identifiers->detectFromText($file->getName(), 'filename') as $record) {
				$records[] = $record;
			}
		}

		$coverCached = false;
		$coverMime = null;
		if (is_string($raw['coverBytes']) && $raw['coverBytes'] !== '' && is_string($raw['coverMime']) && $raw['coverMime'] !== '') {
			$coverCached = $this->writeCoverCache($file->getId(), (string)$file->getEtag(), $raw['coverBytes'], $raw['coverMime']);
			$coverMime = $coverCached ? $raw['coverMime'] : null;
		}

		return [
			'title' => ScalarValue::string($raw['title'] ?? $fallback),
			'subtitle' => $raw['subtitle'],
			'authors' => array_values($raw['authors']),
			'language' => $raw['language'],
			'publisher' => $raw['publisher'],
			'publishedYear' => $raw['publishedYear'],
			'description' => $raw['description'],
			'identifiers' => $records,
			'canonicalIsbn13' => $this->identifiers->canonicalIsbn13($records),
			'identifierConflict' => $this->identifiers->hasConflictingIsbn($records),
			'series' => $raw['series'],
			'seriesIndex' => $raw['seriesIndex'],
			'pageCount' => $raw['pageCount'],
			'subjects' => array_values($raw['subjects']),
			'coverCached' => $coverCached,
			'coverMime' => $coverMime,
			'errors' => array_values($raw['errors']),
		];
	}

	/**
	 * Read the cached cover for a file the caller already resolved for this
	 * user. Generates on demand when missing (e.g. pre-existing index rows).
	 *
	 * @return array{bytes:string,mime:string}|null
	 */
	public function coverFor(string $userId, File $file, string $format): ?array
	{
		$cached = $this->readCoverCache($file->getId(), (string)$file->getEtag());
		if ($cached !== null) {
			return $cached;
		}
		$extracted = $this->extract($userId, $file, $format);
		if (!$extracted['coverCached']) {
			return null;
		}
		return $this->readCoverCache($file->getId(), (string)$file->getEtag());
	}

	/**
	 * Delete cached covers for this file whose etag no longer matches.
	 */
	public function pruneCoverCache(int $fileId, string $currentEtag): void
	{
		$folder = $this->coverFolder();
		if ($folder === null) {
			return;
		}
		$prefix = $fileId . '-';
		foreach ($folder->getDirectoryListing() as $entry) {
			$name = $entry->getName();
			if (str_starts_with($name, $prefix) && !str_contains($name, $this->sanitizeEtag($currentEtag))) {
				try {
					$entry->delete();
				} catch (\Throwable $e) {
					// best-effort: a stale cache entry is pruned by the next scan.
					$this->logger->debug('BookCheck stale cover cache entry kept', ['errorClass' => $e::class]);
				}
			}
		}
	}

	/**
	 * @return array{bytes:string,mime:string}|null
	 */
	private function readCoverCache(int $fileId, string $etag): ?array
	{
		$folder = $this->coverFolder();
		if ($folder === null) {
			return null;
		}
		$base = $fileId . '-' . $this->sanitizeEtag($etag);
		foreach (['jpg', 'png', 'gif', 'webp'] as $ext) {
			try {
				$entry = $folder->getFile($base . '.' . $ext);
				$bytes = $entry->getContent();
				if ($bytes !== '') {
					return ['bytes' => $bytes, 'mime' => $this->mimeForExt($ext)];
				}
			} catch (\Throwable) {
				continue;
			}
		}
		return null;
	}

	private function writeCoverCache(int $fileId, string $etag, string $bytes, string $mime): bool
	{
		$folder = $this->coverFolder();
		if ($folder === null) {
			return false;
		}
		$ext = $this->extForMime($mime);
		if ($ext === null) {
			return false;
		}
		$name = $fileId . '-' . $this->sanitizeEtag($etag) . '.' . $ext;
		try {
			try {
				$entry = $folder->getFile($name);
			} catch (\Throwable) {
				$entry = $folder->newFile($name);
			}
			$entry->putContent($bytes);
			$this->pruneCoverCache($fileId, $etag);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck cover cache write failed', [
				'fileId' => $fileId,
				'errorClass' => $e::class,
			]);
			return false;
		}
	}

	private function coverFolder(): ?ISimpleFolder
	{
		if (array_key_exists(self::COVER_DIR, $this->folders)) {
			return $this->folders[self::COVER_DIR];
		}
		try {
			try {
				$folder = $this->appData->getFolder(self::COVER_DIR);
			} catch (\Throwable) {
				$folder = $this->appData->newFolder(self::COVER_DIR);
			}
			$this->folders[self::COVER_DIR] = $folder;
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck appdata cover folder unavailable', ['errorClass' => $e::class]);
			$this->folders[self::COVER_DIR] = null;
		}
		return $this->folders[self::COVER_DIR];
	}

	private function titleFromName(string $name): string
	{
		$base = preg_replace('/\.(kepub\.epub|epub|mobi|azw3|azw|fb2|pdf|djvu|cbz|cbr|cb7|txt|rtf)$/i', '', $name) ?? $name;
		$base = trim(str_replace(['_', '-'], ' ', $base));
		return $base !== '' ? mb_substr($base, 0, 512) : 'Untitled';
	}

	private function sanitizeEtag(string $etag): string
	{
		$etag = trim($etag, '"');
		return preg_replace('/[^A-Za-z0-9._-]/', '_', $etag) ?? 'etag';
	}

	private function extForMime(string $mime): ?string
	{
		return match (strtolower(trim($mime))) {
			'image/jpeg' => 'jpg',
			'image/png' => 'png',
			'image/gif' => 'gif',
			'image/webp' => 'webp',
			default => null,
		};
	}

	private function mimeForExt(string $ext): string
	{
		return match ($ext) {
			'png' => 'image/png',
			'gif' => 'image/gif',
			'webp' => 'image/webp',
			default => 'image/jpeg',
		};
	}
}
