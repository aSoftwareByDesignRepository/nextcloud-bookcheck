<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-16 / §5.7: Book Request state machine (11 states).
 *
 * Server-authoritative: invalid transitions fail closed with a stable code and
 * no partial write. Settled records are immutable except the delete policy.
 */
final class RequestStateMachine
{
	public const PENDING = 'pending';
	public const APPROVED = 'approved';
	public const SEARCHING = 'searching';
	public const GRABBED = 'grabbed';
	public const DOWNLOADING = 'downloading';
	public const IMPORTING = 'importing';
	public const NEEDS_REVIEW = 'needs_review';
	public const AVAILABLE = 'available';
	public const REJECTED = 'rejected';
	public const CANCELLED = 'cancelled';
	public const FAILED = 'failed';

	/** @var list<string> */
	public const STATES = [
		self::PENDING, self::APPROVED, self::SEARCHING, self::GRABBED, self::DOWNLOADING,
		self::IMPORTING, self::NEEDS_REVIEW, self::AVAILABLE, self::REJECTED,
		self::CANCELLED, self::FAILED,
	];

	/** @var list<string> */
	public const SETTLED = [self::AVAILABLE, self::REJECTED, self::CANCELLED];

	public const ROLE_OWNER = 'owner';
	public const ROLE_MODERATOR = 'moderator';
	public const ROLE_SYSTEM = 'system';

	/** @var array<string,list<string>> */
	private const TRANSITIONS = [
		self::PENDING => [self::APPROVED, self::REJECTED, self::CANCELLED],
		self::APPROVED => [self::SEARCHING, self::AVAILABLE, self::CANCELLED, self::FAILED],
		self::SEARCHING => [self::GRABBED, self::FAILED, self::CANCELLED, self::APPROVED],
		self::GRABBED => [self::DOWNLOADING, self::FAILED, self::CANCELLED],
		self::DOWNLOADING => [self::IMPORTING, self::FAILED, self::CANCELLED],
		self::IMPORTING => [self::AVAILABLE, self::NEEDS_REVIEW, self::FAILED],
		self::NEEDS_REVIEW => [self::AVAILABLE, self::REJECTED, self::FAILED, self::CANCELLED],
		self::AVAILABLE => [],
		self::REJECTED => [],
		self::CANCELLED => [],
		self::FAILED => [],
	];

	public function isSettled(string $state): bool
	{
		return in_array($state, self::SETTLED, true);
	}

	/** @return list<string> */
	public function allowedFrom(string $state): array
	{
		return self::TRANSITIONS[$state] ?? [];
	}

	public function canTransition(string $from, string $to): bool
	{
		return in_array($to, $this->allowedFrom($from), true);
	}

	/**
	 * Role check on top of the graph:
	 * - owner may cancel their own request while it is not settled;
	 * - owner may not approve/reject/advance;
	 * - moderator may run any edge in the graph (and resolve needs_review);
	 * - system (connectors/jobs) may advance acquisition states only.
	 */
	public function canRoleTransition(string $role, string $from, string $to): bool
	{
		if (!$this->canTransition($from, $to)) {
			return false;
		}
		if ($role === self::ROLE_MODERATOR) {
			return true;
		}
		if ($role === self::ROLE_OWNER) {
			return $to === self::CANCELLED;
		}
		if ($role === self::ROLE_SYSTEM) {
			return in_array($from, [self::APPROVED, self::SEARCHING, self::GRABBED, self::DOWNLOADING, self::IMPORTING], true);
		}
		return false;
	}

	/**
	 * Human-readable outcome line (localized through the client catalog in the UI).
	 */
	public function outcomeKey(string $state): string
	{
		return 'requests.state.' . $state;
	}
}
