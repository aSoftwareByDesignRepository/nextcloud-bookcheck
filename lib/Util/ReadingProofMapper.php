<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-18 / AC-18-4 / C4: minimal-fields completion proof for LearnCheck.
 *
 * The allowlist is the contract: LearnCheck receives progress percent, a
 * completed flag, the completion timestamp, the assignment reference and a
 * status label. Annotation text, session timestamps, device names and full
 * history are structurally impossible to include.
 */
final class ReadingProofMapper
{
	/** @var list<string> */
	public const PROOF_FIELDS = [
		'bookRef',
		'assignmentRef',
		'progressPercent',
		'completed',
		'completedAt',
		'status',
	];

	public const DEFAULT_THRESHOLD = 90.0;

	/**
	 * @param array<string,mixed>|null $progress normalized ProgressService row
	 * @param array<string,mixed>|null $assignment assignment summary from LearnCheck
	 * @return array{bookRef:string,assignmentRef:?string,progressPercent:float,completed:bool,completedAt:?string,status:string}
	 */
	public function map(string $bookRef, ?array $progress, ?array $assignment, float $threshold = self::DEFAULT_THRESHOLD): array
	{
		$threshold = max(0.0, min(100.0, $threshold));
		$percent = $progress !== null && $progress['percent'] !== null ? max(0.0, min(100.0, (float)$progress['percent'])) : 0.0;
		$status = $progress !== null ? (string)($progress['status'] ?? 'unread') : 'unread';
		$finished = in_array($status, ['read', 'skimmed'], true);
		$completed = $finished || $percent >= $threshold;

		$completedAt = null;
		if ($completed) {
			$finishedAt = $progress['finishedAt'] ?? null;
			$completedAt = $finishedAt !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$finishedAt) : null;
		}

		$assignmentRef = null;
		if ($assignment !== null) {
			$id = $assignment['id'] ?? $assignment['assignmentId'] ?? null;
			$assignmentRef = is_scalar($id) ? (string)$id : null;
		}

		return [
			'bookRef' => $bookRef,
			'assignmentRef' => $assignmentRef,
			'progressPercent' => round($percent, 2),
			'completed' => $completed,
			'completedAt' => $completedAt,
			'status' => $status,
		];
	}

	/** @param array<string,mixed> $payload */
	public function containsOnlyAllowlistedFields(array $payload): bool
	{
		foreach (array_keys($payload) as $key) {
			if (!in_array($key, self::PROOF_FIELDS, true)) {
				return false;
			}
		}
		return true;
	}
}
