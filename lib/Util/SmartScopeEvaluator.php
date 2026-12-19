<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-09 / AC-09-1: smart-scope rule evaluator.
 *
 * Rules are a bounded tree: {match: all|any, groups: [{match: all|any,
 * rules: [{field, op, value}]}]}. Depth ≤ 2 groups, ≤ 20 rules, known fields
 * and operators only; unknown input is rejected, not guessed.
 *
 * Fields evaluate against one normalized book row:
 * {libraryId, format, status, authors[], language, year, percent, pageCount,
 *  addedAt, startedAt, finishedAt, issueYear}
 */
final class SmartScopeEvaluator
{
	public const MAX_RULES = 20;
	public const MAX_GROUPS = 5;

	public const FIELDS = [
		'library', 'format', 'status', 'author', 'series', 'language', 'year',
		'progress', 'pageCount', 'addedDays', 'started', 'finished', 'issueYear', 'title',
	];

	public const OPERATORS = ['is', 'isNot', 'contains', 'gt', 'gte', 'lt', 'lte', 'between', 'inLastDays'];

	/**
	 * Validate and canonicalize a rules document.
	 *
	 * @param mixed $rules
	 * @return array{match:string,groups:list<array{match:string,rules:list<array{field:string,op:string,value:mixed}>}>}
	 * @throws \InvalidArgumentException on any malformed field/operator/depth
	 */
	public function validate(mixed $rules): array
	{
		if (!is_array($rules) || !isset($rules['groups']) || !is_array($rules['groups'])) {
			throw new \InvalidArgumentException('rules');
		}
		$match = $this->matchMode($rules['match'] ?? 'all');
		if (count($rules['groups']) > self::MAX_GROUPS) {
			throw new \InvalidArgumentException('groups');
		}
		$groups = [];
		$totalRules = 0;
		foreach ($rules['groups'] as $group) {
			if (!is_array($group) || !isset($group['rules']) || !is_array($group['rules'])) {
				throw new \InvalidArgumentException('group');
			}
			$cleanRules = [];
			foreach ($group['rules'] as $rule) {
				if (!is_array($rule)) {
					throw new \InvalidArgumentException('rule');
				}
				$field = (string)($rule['field'] ?? '');
				$op = (string)($rule['op'] ?? '');
				if (!in_array($field, self::FIELDS, true) || !in_array($op, self::OPERATORS, true)) {
					throw new \InvalidArgumentException('rule_field');
				}
				$value = $rule['value'] ?? null;
				if (!is_scalar($value) && !is_array($value)) {
					throw new \InvalidArgumentException('rule_value');
				}
				$cleanRules[] = ['field' => $field, 'op' => $op, 'value' => $value];
				$totalRules++;
			}
			if ($cleanRules === []) {
				throw new \InvalidArgumentException('empty_group');
			}
			$groups[] = ['match' => $this->matchMode($group['match'] ?? 'all'), 'rules' => $cleanRules];
		}
		if ($totalRules === 0) {
			throw new \InvalidArgumentException('empty_rules');
		}
		if ($totalRules > self::MAX_RULES) {
			throw new \InvalidArgumentException('too_many_rules');
		}
		return ['match' => $match, 'groups' => $groups];
	}

	/**
	 * @param array{match:string,groups:list<array{match:string,rules:list<array{field:string,op:string,value:mixed}>}>} $rules canonical document
	 * @param array<string,mixed> $book normalized book row
	 */
	public function matches(array $rules, array $book): bool
	{
		$groupResults = [];
		foreach ($rules['groups'] as $group) {
			$ruleResults = [];
			foreach ($group['rules'] as $rule) {
				$ruleResults[] = $this->matchesRule($rule, $book);
			}
			$groupResults[] = $group['match'] === 'any' ? in_array(true, $ruleResults, true) : !in_array(false, $ruleResults, true);
		}
		return $rules['match'] === 'any' ? in_array(true, $groupResults, true) : !in_array(false, $groupResults, true);
	}

	/** @param array{field:string,op:string,value:mixed} $rule @param array<string,mixed> $book */
	private function matchesRule(array $rule, array $book): bool
	{
		$field = $rule['field'];
		$op = $rule['op'];
		$value = $rule['value'];

		if ($field === 'author') {
			$authors = array_map('mb_strtolower', array_map('strval', is_array($book['authors'] ?? null) ? $book['authors'] : []));
			$needle = mb_strtolower(trim((string)$value));
			return match ($op) {
				'is' => in_array($needle, $authors, true),
				'isNot' => !in_array($needle, $authors, true),
				'contains' => $this->anyContains($authors, $needle),
				default => false,
			};
		}

		if ($field === 'title') {
			$title = mb_strtolower((string)($book['title'] ?? ''));
			$needle = mb_strtolower(trim((string)$value));
			return match ($op) {
				'contains' => $needle !== '' && str_contains($title, $needle),
				'is' => $title === $needle,
				'isNot' => $title !== $needle,
				default => false,
			};
		}

		if ($field === 'addedDays') {
			$addedAt = (int)($book['addedAt'] ?? 0);
			if ($op !== 'inLastDays' || !is_numeric($value) || $addedAt < 1) {
				return false;
			}
			return $addedAt >= time() - ((int)$value) * 86400;
		}

		$actual = match ($field) {
			'library' => $book['libraryId'] ?? null,
			'format' => $book['format'] ?? null,
			'status' => $book['status'] ?? null,
			'series' => $book['series'] ?? null,
			'language' => $book['language'] ?? null,
			'year' => $book['year'] ?? null,
			'progress' => $book['percent'] ?? null,
			'pageCount' => $book['pageCount'] ?? null,
			'started' => $book['startedAt'] ?? null,
			'finished' => $book['finishedAt'] ?? null,
			'issueYear' => $book['issueYear'] ?? null,
			default => null,
		};

		return match ($op) {
			'is' => is_array($value) ? in_array($actual, $value, false) : $this->looseEquals($actual, $value),
			'isNot' => is_array($value) ? !in_array($actual, $value, false) : !$this->looseEquals($actual, $value),
			'contains' => is_string($actual) && str_contains(mb_strtolower($actual), mb_strtolower((string)$value)),
			'gt', 'gte', 'lt', 'lte' => $this->compare($actual, $value, $op),
			'between' => is_array($value) && count($value) === 2
				&& $this->compare($actual, $value[0], 'gte') && $this->compare($actual, $value[1], 'lte'),
			default => false,
		};
	}

	private function compare(mixed $actual, mixed $value, string $op): bool
	{
		if ($actual === null || !is_numeric($actual) || !is_numeric($value)) {
			return false;
		}
		$a = (float)$actual;
		$v = (float)$value;
		return match ($op) {
			'gt' => $a > $v,
			'gte' => $a >= $v,
			'lt' => $a < $v,
			'lte' => $a <= $v,
			default => false,
		};
	}

	private function looseEquals(mixed $actual, mixed $value): bool
	{
		if ($actual === null) {
			return $value === null || $value === '';
		}
		if (is_numeric($actual) && is_numeric($value)) {
			return (float)$actual === (float)$value;
		}
		return (string)$actual === (string)$value;
	}

	/** @param list<string> $haystack */
	private function anyContains(array $haystack, string $needle): bool
	{
		if ($needle === '') {
			return false;
		}
		foreach ($haystack as $item) {
			if (str_contains($item, $needle)) {
				return true;
			}
		}
		return false;
	}

	private function matchMode(mixed $value): string
	{
		$value = (string)$value;
		if (!in_array($value, ['all', 'any'], true)) {
			throw new \InvalidArgumentException('match');
		}
		return $value;
	}
}
