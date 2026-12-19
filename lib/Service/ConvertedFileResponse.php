<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\SimpleFS\ISimpleFile;

/**
 * FM-29: streams a cached converted file with constant memory and optional
 * HTTP Range support. The cache is never authoritative: the controller
 * re-checked source access/etag before constructing this response.
 */
class ConvertedFileResponse extends Response implements ICallbackResponse
{
	public function __construct(
		private ISimpleFile $file,
		private string $mime,
		private string $filename,
		private int $size,
		private ?array $range,
		private int $status,
	) {
		$headers = [
			'Content-Type' => $mime,
			'Accept-Ranges' => 'bytes',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control' => 'private, no-store',
			'Content-Disposition' => 'attachment; filename*=UTF-8\'\'' . rawurlencode($filename),
		];
		if ($range !== null) {
			$headers['Content-Range'] = sprintf('bytes %d-%d/%d', $range['start'], $range['end'], $size);
			$headers['Content-Length'] = (string)($range['end'] - $range['start'] + 1);
		} else {
			$headers['Content-Length'] = (string)$size;
		}
		parent::__construct($status, $headers);
	}

	public function callback(IOutput $output): void
	{
		$stream = $this->file->read();
		if (!is_resource($stream)) {
			return;
		}
		try {
			$offset = $this->range['start'] ?? 0;
			$remaining = $this->range !== null ? $this->range['end'] - $this->range['start'] + 1 : $this->size;
			if ($offset > 0) {
				if (@fseek($stream, $offset, SEEK_SET) !== 0) {
					$discarded = 0;
					while ($discarded < $offset) {
						$chunk = fread($stream, min(8192, $offset - $discarded));
						if ($chunk === false || $chunk === '') {
							return;
						}
						$discarded += strlen($chunk);
					}
				}
			}
			$sent = 0;
			while ($sent < $remaining) {
				$chunk = fread($stream, (int)min(8192, $remaining - $sent));
				if ($chunk === false || $chunk === '') {
					break;
				}
				echo $chunk;
				$sent += strlen($chunk);
			}
		} finally {
			fclose($stream);
		}
	}
}
