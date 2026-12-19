<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * Aggregates facet counts for the library filter panel from the user's own
 * index rows. Pure domain logic (no OCP) so it is unit-testable on the host.
 */
final class FacetAggregator {
	/**
	 * @param list<array{format?:mixed,status?:mixed,authors_json?:mixed}> $rows
	 * @return array{authors:list<array{value:string,count:int}>,formats:list<array{value:string,count:int}>,statuses:list<array{value:string,count:int}>}
	 */
	public static function aggregate(array $rows, int $topAuthors = 50): array {
		$authors = [];
		$formats = [];
		$statuses = [];
		$series = [];
		foreach ($rows as $row) {
			$format = strtolower(trim(is_string($row['format'] ?? null) ? $row['format'] : ''));
			if ($format !== '') {
				$formats[$format] = ($formats[$format] ?? 0) + 1;
			}
			$status = is_string($row['status'] ?? null) ? $row['status'] : '';
			if ($status !== '') {
				$statuses[$status] = ($statuses[$status] ?? 0) + 1;
			}
			$seriesName = is_string($row['series'] ?? null) ? trim($row['series']) : '';
			if ($seriesName !== '') {
				$series[$seriesName] = ($series[$seriesName] ?? 0) + 1;
			}
			$decoded = json_decode(is_string($row['authors_json'] ?? null) ? $row['authors_json'] : '[]', true);
			if (!is_array($decoded)) {
				continue;
			}
			foreach (array_unique(array_filter($decoded, 'is_string')) as $author) {
				$author = trim($author);
				if ($author !== '') {
					$authors[$author] = ($authors[$author] ?? 0) + 1;
				}
			}
		}
		return [
			'authors' => self::pack($authors, $topAuthors),
			'formats' => self::pack($formats),
			'statuses' => self::pack($statuses),
			'series' => self::pack($series),
		];
	}

	/**
	 * @param array<string,int> $counts
	 * @return list<array{value:string,count:int}>
	 */
	private static function pack(array $counts, int $cap = 0): array {
		$rows = [];
		foreach ($counts as $value => $count) {
			$rows[] = ['value' => (string)$value, 'count' => (int)$count];
		}
		usort($rows, static fn(array $a, array $b): int => $b['count'] <=> $a['count'] ?: strnatcasecmp($a['value'], $b['value']));
		if ($cap > 0) {
			$rows = array_slice($rows, 0, $cap);
		}
		return $rows;
	}
}
