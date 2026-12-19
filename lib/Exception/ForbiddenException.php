<?php

declare(strict_types=1);

namespace OCA\BookCheck\Exception;

/**
 * 403 for a caller who has a relationship to the resource but lacks the
 * role (FM-27 `collection_forbidden`). Callers without any relationship get
 * the uniform 404 instead.
 */
class ForbiddenException extends \RuntimeException
{
	/** @var array<string,string> */
	private array $fields;

	/** @param array<string,string> $fields */
	public function __construct(string $message = 'You do not have permission to do that.', array $fields = [])
	{
		parent::__construct($message);
		$this->fields = $fields;
	}

	/** @return array<string,string> */
	public function getFields(): array
	{
		return $this->fields;
	}
}
