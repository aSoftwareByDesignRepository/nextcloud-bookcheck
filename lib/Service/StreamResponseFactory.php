<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\AppFramework\Http;
use OCP\Files\File;

/**
 * Builds Range/conditional responses for book file streaming (AC-FA-6).
 */
class StreamResponseFactory
{
	public function __construct(private FileAccessService $fileAccess)
	{
	}

	public function createFromFile(File $file, ?string $rangeHeader, ?string $ifNoneMatch, ?string $ifRange): RangeStreamResponse|NotModifiedStreamResponse
	{
		$fileSize = $file->getSize();
		if ($fileSize < 0) {
			$fileSize = 0;
		}
		$etag = $file->getEtag();
		$mime = $file->getMimeType() ?: 'application/octet-stream';

		if ($ifNoneMatch !== null && $this->etagMatches($ifNoneMatch, $etag) && ($ifRange === null || $this->etagMatches($ifRange, $etag))) {
			return new NotModifiedStreamResponse($etag, $mime);
		}

		$range = $rangeHeader !== null ? $this->parseRange($rangeHeader, $fileSize) : null;
		if ($rangeHeader !== null && $ifRange !== null && !$this->etagMatches($ifRange, $etag)) {
			// RFC 7233 §3.2: stale validator means serve the full fresh file.
			$range = null;
		}

		if ($range === false) {
			return new RangeStreamResponse($file, fopen('php://memory', 'rb'), $fileSize, $mime, $etag, null, Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE);
		}

		$stream = $this->fileAccess->openReadStream($file);
		$status = $range !== null ? Http::STATUS_PARTIAL_CONTENT : Http::STATUS_OK;
		return new RangeStreamResponse($file, $stream, $fileSize, $mime, $etag, $range, $status);
	}

	/**
	 * @return array{start:int,end:int}|null|false null = full file, false = unsatisfiable
	 */
	public function parseRange(string $header, int $fileSize): array|null|false
	{
		$header = trim($header);
		if (!str_starts_with(strtolower($header), 'bytes=')) {
			return null;
		}
		$spec = trim(substr($header, 6));
		if (str_contains($spec, ',')) {
			return false; // multi-range unsupported
		}
		if (preg_match('/^(\d+)-(\d*)$/', $spec, $m) === 1) {
			$start = (int)$m[1];
			$end = $m[2] !== '' ? (int)$m[2] : $fileSize - 1;
		} elseif (preg_match('/^-(\d+)$/', $spec, $m) === 1) {
			$suffix = (int)$m[1];
			if ($suffix <= 0) {
				return false;
			}
			$start = max(0, $fileSize - $suffix);
			$end = $fileSize - 1;
		} else {
			return false;
		}
		if ($fileSize === 0) {
			return ($start === 0 && $end === 0) ? ['start' => 0, 'end' => 0] : false;
		}
		if ($start > $end || $start >= $fileSize) {
			return false;
		}
		$end = min($end, $fileSize - 1);
		return ['start' => $start, 'end' => $end];
	}

	private function etagMatches(string $header, string $etag): bool
	{
		$etag = trim($etag, '"');
		foreach (explode(',', $header) as $part) {
			$part = trim($part);
			if ($part === '*' || trim($part, '"') === $etag) {
				return true;
			}
		}
		return false;
	}
}
