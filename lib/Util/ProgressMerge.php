<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-04: pure reconciliation of two reading-progress rows when duplicate book
 * records are merged.
 *
 * Position: the furthest percentage wins; on a tie the more recently updated
 * row wins. Furthest locator keeps the maximum independently (a device may have
 * the furthest mark while another has the newer position). Status never
 * downgrades "read". Started is the earliest, finished the latest.
 */
final class ProgressMerge
{
	/**
	 * @param array<string,mixed> $keep normalized progress row
	 * @param array<string,mixed> $drop normalized progress row
	 * @return array{
	 *   winner:string, percent:?float, locator:?array, furthestPercent:?float,
	 *   furthestLocator:?array, status:string, startedAt:?int, finishedAt:?int
	 * }
	 */
	public function merge(array $keep, array $drop): array
	{
		$positionSource = $this->pickSource($keep, $drop, 'percent');
		$furthestSource = $this->pickSource($keep, $drop, 'furthestPercent');
		$position = $positionSource === 'keep' ? $keep : $drop;
		$furthest = $furthestSource === 'keep' ? $keep : $drop;

		$status = 'unread';
		if ((string)($keep['status'] ?? '') === 'read' || (string)($drop['status'] ?? '') === 'read') {
			$status = 'read';
		} else {
			$newer = ((int)($drop['updatedAt'] ?? 0) > (int)($keep['updatedAt'] ?? 0)) ? $drop : $keep;
			$status = (string)($newer['status'] ?? 'unread');
		}

		return [
			'winner' => $positionSource,
			'percent' => $this->number($position['percent'] ?? null),
			'locator' => is_array($position['locator'] ?? null) ? $position['locator'] : null,
			'furthestPercent' => $this->number($furthest['furthestPercent'] ?? null),
			'furthestLocator' => is_array($furthest['furthestLocator'] ?? null) ? $furthest['furthestLocator'] : null,
			'status' => $status,
			'startedAt' => $this->extreme($keep, $drop, 'startedAt', true),
			'finishedAt' => $this->extreme($keep, $drop, 'finishedAt', false),
		];
	}

	/**
	 * @param array<string,mixed> $keep
	 * @param array<string,mixed> $drop
	 */
	private function pickSource(array $keep, array $drop, string $field): string
	{
		$k = $this->number($keep[$field] ?? null) ?? -1.0;
		$d = $this->number($drop[$field] ?? null) ?? -1.0;
		if ($d > $k) {
			return 'drop';
		}
		if ($k > $d) {
			return 'keep';
		}
		return (int)($drop['updatedAt'] ?? 0) > (int)($keep['updatedAt'] ?? 0) ? 'drop' : 'keep';
	}

	/**
	 * @param array<string,mixed> $keep
	 * @param array<string,mixed> $drop
	 */
	private function extreme(array $keep, array $drop, string $field, bool $minimum): ?int
	{
		$values = [];
		foreach ([$keep[$field] ?? null, $drop[$field] ?? null] as $value) {
			if ($value !== null && is_numeric($value)) {
				$values[] = (int)$value;
			}
		}
		if ($values === []) {
			return null;
		}
		return $minimum ? min($values) : max($values);
	}

	private function number(mixed $value): ?float
	{
		return is_numeric($value) ? (float)$value : null;
	}
}
