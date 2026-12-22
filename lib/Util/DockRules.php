<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-03 Library Dock rules, kept pure so the hold/file decision is testable
 * without Nextcloud.
 *
 * Metadata precedence is layered, never guessed:
 * - `safe_merge`: embedded is the base; local sidecar then fetched fill gaps;
 *   the user's selected overlay wins per field.
 * - `fetched_only`: selected > fetched.
 * - `embedded_only`: selected > embedded.
 * A field is only taken when non-empty, so a provider can never blank a value.
 */
final class DockRules
{
	public const MODE_SAFE_MERGE = 'safe_merge';
	public const MODE_FETCHED_ONLY = 'fetched_only';
	public const MODE_EMBEDDED_ONLY = 'embedded_only';
	/** @var list<string> */
	public const METADATA_MODES = [self::MODE_SAFE_MERGE, self::MODE_FETCHED_ONLY, self::MODE_EMBEDDED_ONLY];

	public const DEFAULT_THRESHOLD = 85;
	public const MIN_THRESHOLD = 50;
	public const MAX_THRESHOLD = 100;

	public const HOLD_LOW_MATCH = 'low_match';
	public const HOLD_ALREADY_IN_LIBRARY = 'already_in_library';
	public const HOLD_FORMAT = 'format_not_allowed';
	public const HOLD_LAYOUT = 'layout_mismatch';
	public const HOLD_PATH_TAKEN = 'path_taken';
	public const HOLD_NO_DESTINATION = 'no_destination';
	public const HOLD_FOLDER_REMOVED = 'folder_removed';
	public const HOLD_WAITING = 'waiting_for_manager';
	public const HOLD_PARSER = 'parser_error';

	public const STATUS_HOLD = 'hold';
	public const STATUS_WORKING = 'working';
	public const STATUS_READY = 'ready';
	public const STATUS_ERROR = 'error';
	public const STATUS_FILED = 'filed';
	public const STATUS_DISCARDED = 'discarded';

	/** Metadata fields the dock can show/merge (bounded allowlist). */
	public const FIELDS = ['title', 'subtitle', 'authors', 'series', 'seriesIndex', 'publisher', 'year', 'language', 'isbn13', 'description'];

	public static function metadataMode(string $mode): string
	{
		return in_array($mode, self::METADATA_MODES, true) ? $mode : self::MODE_SAFE_MERGE;
	}

	public static function threshold(mixed $value): int
	{
		if (!is_numeric($value)) {
			return self::DEFAULT_THRESHOLD;
		}
		return max(self::MIN_THRESHOLD, min(self::MAX_THRESHOLD, (int)$value));
	}

	/**
	 * @param array<string,mixed> $embedded
	 * @param array<string,mixed> $local
	 * @param array<string,mixed> $fetched
	 * @param array<string,mixed> $selected
	 * @return array<string,mixed>
	 */
	public static function mergeMetadata(string $mode, array $embedded, array $local, array $fetched, array $selected): array
	{
		$layers = match (self::metadataMode($mode)) {
			self::MODE_FETCHED_ONLY => [$fetched],
			self::MODE_EMBEDDED_ONLY => [$embedded],
			default => [$embedded, $local, $fetched],
		};
		$out = [];
		foreach (self::FIELDS as $field) {
			$value = null;
			foreach ($layers as $layer) {
				$candidate = $layer[$field] ?? null;
				if (!self::isEmpty($candidate)) {
					$value = $candidate;
				}
			}
			$chosen = $selected[$field] ?? null;
			if (!self::isEmpty($chosen)) {
				$value = $chosen;
			}
			if ($value !== null) {
				$out[$field] = $value;
			}
		}
		return $out;
	}

	/**
	 * First blocking reason wins; `null` means the item is ready to file.
	 *
	 * @param array{
	 *   folderRemoved?:bool, noDestination?:bool, parserError?:bool,
	 *   formatAllowed?:bool, layoutFits?:bool, pathTaken?:bool,
	 *   waitingForManager?:bool, alreadyInLibrary?:bool,
	 *   score?:int|null, threshold?:int
	 * } $context
	 */
	public static function holdReason(array $context): ?string
	{
		if ($context['folderRemoved'] ?? false) {
			return self::HOLD_FOLDER_REMOVED;
		}
		if ($context['noDestination'] ?? false) {
			return self::HOLD_NO_DESTINATION;
		}
		if ($context['parserError'] ?? false) {
			return self::HOLD_PARSER;
		}
		if (($context['formatAllowed'] ?? true) === false) {
			return self::HOLD_FORMAT;
		}
		if (($context['layoutFits'] ?? true) === false) {
			return self::HOLD_LAYOUT;
		}
		if ($context['pathTaken'] ?? false) {
			return self::HOLD_PATH_TAKEN;
		}
		if ($context['waitingForManager'] ?? false) {
			return self::HOLD_WAITING;
		}
		if ($context['alreadyInLibrary'] ?? false) {
			return self::HOLD_ALREADY_IN_LIBRARY;
		}
		$score = $context['score'] ?? null;
		$threshold = self::threshold($context['threshold'] ?? self::DEFAULT_THRESHOLD);
		if ($score !== null && (int)$score < $threshold) {
			return self::HOLD_LOW_MATCH;
		}
		return null;
	}

	public static function statusFor(?string $holdReason): string
	{
		if ($holdReason === null) {
			return self::STATUS_READY;
		}
		return in_array($holdReason, [self::HOLD_FOLDER_REMOVED, self::HOLD_PARSER, self::HOLD_NO_DESTINATION], true)
			? self::STATUS_ERROR
			: self::STATUS_HOLD;
	}

	private static function isEmpty(mixed $value): bool
	{
		return $value === null || $value === '' || $value === [];
	}
}
