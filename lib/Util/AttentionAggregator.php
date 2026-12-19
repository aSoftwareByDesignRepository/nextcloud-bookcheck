<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-28 / FC-0.4: `check.attention` payload aggregation.
 *
 * Pure mapping from actor-scoped counts to the family contract:
 * `{kind, count, labelKey, severity, deepLink, viewCount:0}`.
 * Identifiers/counts only: never book text, titles or another user's data.
 * `request_pending` is moderator-only; empty kinds are omitted.
 */
final class AttentionAggregator
{
	public const KIND_DOCK_REVIEW = 'dock_review';
	public const KIND_REQUEST_PENDING = 'request_pending';
	public const KIND_SYNC_CONFLICT = 'sync_conflict';

	/** @var list<string> */
	public const KINDS = [self::KIND_REQUEST_PENDING, self::KIND_SYNC_CONFLICT, self::KIND_DOCK_REVIEW];

	/**
	 * @param array{dockReview:int,requestPending:int,syncConflict:int} $counts
	 * @return list<array{kind:string,count:int,labelKey:string,severity:string,deepLink:string,viewCount:int}>
	 */
	public function items(array $counts, bool $isModerator): array
	{
		$available = [
			self::KIND_DOCK_REVIEW => [
				'count' => max(0, (int)($counts['dockReview'] ?? 0)),
				'labelKey' => 'attention.dock_review',
				'severity' => 'info',
				'deepLink' => 'bookcheck.page.library',
			],
			self::KIND_REQUEST_PENDING => [
				'count' => max(0, (int)($counts['requestPending'] ?? 0)),
				'labelKey' => 'attention.request_pending',
				'severity' => 'warning',
				'deepLink' => 'bookcheck.page.index',
			],
			self::KIND_SYNC_CONFLICT => [
				'count' => max(0, (int)($counts['syncConflict'] ?? 0)),
				'labelKey' => 'attention.sync_conflict',
				'severity' => 'error',
				'deepLink' => 'bookcheck.page.library',
			],
		];

		$out = [];
		foreach (self::KINDS as $kind) {
			$entry = $available[$kind];
			if ($entry['count'] < 1) {
				continue;
			}
			if ($kind === self::KIND_REQUEST_PENDING && !$isModerator) {
				continue; // permission-gated kind
			}
			$out[] = [
				'kind' => $kind,
				'count' => $entry['count'],
				'labelKey' => $entry['labelKey'],
				'severity' => $entry['severity'],
				'deepLink' => $entry['deepLink'],
				'viewCount' => 0,
			];
		}
		return $out;
	}
}
