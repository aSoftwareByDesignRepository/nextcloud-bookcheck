<?php

declare(strict_types=1);

namespace OCA\BookCheck\Flow;

use OCP\EventDispatcher\Event;

/**
 * FM-19 Flow event base. Payload is deliberately minimal and safe:
 * a book/request id plus the acting user id - never titles, annotations or
 * reading content (AC-19-5).
 */
abstract class BookFlowEvent extends Event
{
	public function __construct(
		private readonly string $userId,
		private readonly int $subjectId,
	) {
		parent::__construct();
	}

	public function getUserId(): string
	{
		return $this->userId;
	}

	public function getSubjectId(): int
	{
		return $this->subjectId;
	}
}
