<?php

declare(strict_types=1);

namespace OCA\BookCheck\Support;

/**
 * Explicit scalar coercion for untrusted input (request params, decoded JSON,
 * parsed book metadata). PHP casts silently mangle arrays/objects
 * (`(int)["x"] → 1`, `(string)["x"] → "Array"`); these helpers only accept
 * values that are genuinely scalar and otherwise return the documented
 * default.
 */
final class ScalarValue {
	public static function string(mixed $value, string $default = ''): string {
		if (is_string($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return (string)$value;
		}
		return $default;
	}

	public static function int(mixed $value): ?int {
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
			return (int)$value;
		}
		if (is_float($value) && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) {
			return (int)$value;
		}
		return null;
	}

	public static function float(mixed $value): ?float {
		if (is_int($value) || is_float($value)) {
			return (float)$value;
		}
		if (is_string($value) && is_numeric($value)) {
			return (float)$value;
		}
		return null;
	}

	public static function bool(mixed $value): bool {
		return $value === true || $value === 1 || $value === '1' || $value === 'true';
	}

	/** @return list<string> */
	public static function stringList(mixed $value): array {
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $item) {
			if (is_string($item) && $item !== '') {
				$out[] = $item;
			}
		}
		return $out;
	}
}
