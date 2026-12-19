<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

class ValidationException extends \RuntimeException {
	/** @param array<string,string> $fields */
	public function __construct(string $message, private array $fields = [], int $code = 0) {
		parent::__construct($message, $code);
	}

	/** @return array<string,string> */
	public function getFields(): array {
		return $this->fields;
	}
}
