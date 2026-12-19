<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * 304 response for conditional requests (If-None-Match).
 */
class NotModifiedStreamResponse extends Response implements ICallbackResponse
{
	public function __construct(private string $etag, private string $mimeType)
	{
		parent::__construct(Http::STATUS_NOT_MODIFIED, [
			'ETag' => '"' . $etag . '"',
			'Content-Type' => $mimeType,
			'Cache-Control' => 'private, max-age=0, must-revalidate',
		]);
	}

	public function callback(IOutput $output): void
	{
	}
}
