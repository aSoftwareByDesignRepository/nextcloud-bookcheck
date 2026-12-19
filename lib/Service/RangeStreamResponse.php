<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;

/**
 * AC-FA-6: HTTP Range-aware streaming response through fopen() only,
 * constant PHP memory (chunked reads), 206/416 semantics.
 */
class RangeStreamResponse extends Response implements ICallbackResponse
{
	/** @var resource|null */
	private $stream;

	/**
	 * @param resource $stream
	 * @param array{start:int,end:int}|null $range
	 */
	public function __construct(
		private File $file,
		$stream,
		private int $fileSize,
		private string $mimeType,
		private string $etag,
		private ?array $range,
		private int $statusCode,
	) {
		$this->stream = $stream;
		parent::__construct($statusCode, $this->buildHeaders());
	}

	/** @return array<string, string> */
	private function buildHeaders(): array
	{
		$headers = [
			'Content-Type' => $this->mimeType,
			'Accept-Ranges' => 'bytes',
			'ETag' => '"' . $this->etag . '"',
			'Cache-Control' => 'private, max-age=0, must-revalidate',
			'Pragma' => 'no-cache',
			'X-Content-Type-Options' => 'nosniff',
		];

		if ($this->range !== null) {
			$start = $this->range['start'];
			$end = $this->range['end'];
			$headers['Content-Range'] = sprintf('bytes %d-%d/%d', $start, $end, $this->fileSize);
			$headers['Content-Length'] = (string)($end - $start + 1);
		} elseif ($this->statusCode === Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE) {
			$headers['Content-Range'] = sprintf('bytes */%d', $this->fileSize);
		} else {
			$headers['Content-Length'] = (string)$this->fileSize;
		}

		return $headers;
	}

	public function callback(IOutput $output): void
	{
		if (!is_resource($this->stream)) {
			return;
		}
		if ($this->range !== null) {
			$this->seekTo($this->range['start']);
			$this->streamChunked($this->range['end'] - $this->range['start'] + 1);
		} else {
			$this->streamChunked($this->fileSize);
		}
		fclose($this->stream);
		$this->stream = null;
	}

	private function seekTo(int $offset): void
	{
		if ($offset <= 0) {
			return;
		}
		if (@fseek($this->stream, $offset, SEEK_SET) === 0) {
			return;
		}
		$discarded = 0;
		while ($discarded < $offset) {
			$chunk = fread($this->stream, min(8192, $offset - $discarded));
			if ($chunk === false || $chunk === '') {
				break;
			}
			$discarded += strlen($chunk);
		}
	}

	private function streamChunked(int $bytesToSend): void
	{
		$sent = 0;
		while ($sent < $bytesToSend) {
			$chunk = fread($this->stream, min(8192, $bytesToSend - $sent));
			if ($chunk === false || $chunk === '') {
				break;
			}
			echo $chunk;
			$sent += strlen($chunk);
		}
	}
}
