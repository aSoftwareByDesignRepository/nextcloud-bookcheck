<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

class ConflictException extends \RuntimeException {
	/** @param array<string,mixed> $payload */
	public function __construct(string $message, private array $payload = [], int $code = 0) {
		parent::__construct($message, $code);
	}

	/** @return array<string,mixed> */
	public function getPayload(): array {
		return $this->payload;
	}
}
