<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * FM-25 / INV-5: streams a generated export from a temp file with constant
 * memory, then deletes it. Never persisted under a web-reachable path.
 */
class TempFileDownloadResponse extends Response implements ICallbackResponse
{
	public function __construct(
		private string $path,
		private string $filename,
		private string $contentType = 'application/zip',
	) {
		parent::__construct(200, [
			'Content-Type' => $contentType,
			'Content-Length' => (string)(is_file($path) ? filesize($path) : 0),
			'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"',
			'Cache-Control' => 'no-store, private',
			'X-Content-Type-Options' => 'nosniff',
		]);
	}

	public function callback(IOutput $output): void
	{
		try {
			$handle = is_file($this->path) ? fopen($this->path, 'rb') : false;
			if ($handle === false) {
				return;
			}
			try {
				while (!feof($handle)) {
					$chunk = fread($handle, 8192);
					if ($chunk === false || $chunk === '') {
						break;
					}
					echo $chunk;
				}
			} finally {
				fclose($handle);
			}
		} finally {
			@unlink($this->path);
		}
	}
}
