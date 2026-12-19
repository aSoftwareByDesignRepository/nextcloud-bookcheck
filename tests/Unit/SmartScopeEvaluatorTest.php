<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\SmartScopeEvaluator;
use PHPUnit\Framework\TestCase;

/**
 * FM-09 / AC-09-1: smart scope rules.
 */
final class SmartScopeEvaluatorTest extends TestCase
{
	private SmartScopeEvaluator $e;

	protected function setUp(): void
	{
		$this->e = new SmartScopeEvaluator();
	}

	private function book(array $overrides = []): array
	{
		return array_merge([
			'libraryId' => 1,
			'format' => 'epub',
			'status' => 'reading',
			'authors' => ['Frank Herbert'],
			'language' => 'en',
			'year' => 1965,
			'percent' => 42.0,
			'pageCount' => 412,
			'addedAt' => time() - 3 * 86400,
			'startedAt' => null,
			'finishedAt' => null,
			'title' => 'Dune',
			'issueYear' => null,
		], $overrides);
	}

	private function rules(array $groups, string $match = 'all'): array
	{
		return $this->e->validate(['match' => $match, 'groups' => $groups]);
	}

	public function testUnreadSciFiOver400PagesRatedStyleScope(): void
	{
		$rules = $this->rules([
			['match' => 'all', 'rules' => [
				['field' => 'status', 'op' => 'is', 'value' => 'unread'],
				['field' => 'author', 'op' => 'contains', 'value' => 'herbert'],
				['field' => 'pageCount', 'op' => 'gt', 'value' => 400],
			]],
		]);
		self::assertTrue($this->e->matches($rules, $this->book(['status' => 'unread'])));
		self::assertFalse($this->e->matches($rules, $this->book(['status' => 'reading'])));
		self::assertFalse($this->e->matches($rules, $this->book(['status' => 'unread', 'pageCount' => 100])));
	}

	public function testMembershipUpdatesWhenBookChanges(): void
	{
		$rules = $this->rules([['rules' => [['field' => 'progress', 'op' => 'gte', 'value' => 50]]]]);
		self::assertFalse($this->e->matches($rules, $this->book(['percent' => 49])));
		self::assertTrue($this->e->matches($rules, $this->book(['percent' => 50])));
	}

	public function testAnyGroupSemantics(): void
	{
		$rules = $this->rules([
			['rules' => [['field' => 'format', 'op' => 'is', 'value' => 'pdf']]],
			['rules' => [['field' => 'language', 'op' => 'is', 'value' => 'de']]],
		], 'any');
		self::assertTrue($this->e->matches($rules, $this->book(['format' => 'pdf', 'language' => 'en'])));
		self::assertTrue($this->e->matches($rules, $this->book(['format' => 'epub', 'language' => 'de'])));
		self::assertFalse($this->e->matches($rules, $this->book(['format' => 'epub', 'language' => 'en'])));
	}

	public function testBetweenAndInList(): void
	{
		$rules = $this->rules([['rules' => [
			['field' => 'year', 'op' => 'between', 'value' => [1960, 1970]],
			['field' => 'format', 'op' => 'is', 'value' => ['epub', 'pdf']],
		]]]);
		self::assertTrue($this->e->matches($rules, $this->book()));
		self::assertFalse($this->e->matches($rules, $this->book(['year' => 2020])));
		self::assertFalse($this->e->matches($rules, $this->book(['format' => 'cbz'])));
	}

	public function testAddedInLastDays(): void
	{
		$rules = $this->rules([['rules' => [['field' => 'addedDays', 'op' => 'inLastDays', 'value' => 7]]]]);
		self::assertTrue($this->e->matches($rules, $this->book()));
		self::assertFalse($this->e->matches($rules, $this->book(['addedAt' => time() - 30 * 86400])));
	}

	public function testIsNotAuthor(): void
	{
		$rules = $this->rules([['rules' => [['field' => 'author', 'op' => 'isNot', 'value' => 'Frank Herbert']]]]);
		self::assertFalse($this->e->matches($rules, $this->book()));
		self::assertTrue($this->e->matches($rules, $this->book(['authors' => ['Someone Else']])));
	}

	public function testRejectsUnknownFieldAndOperator(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->e->validate(['groups' => [['rules' => [['field' => 'isAdmin', 'op' => 'is', 'value' => true]]]]]);
	}

	public function testRejectsUnknownOperator(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->e->validate(['groups' => [['rules' => [['field' => 'format', 'op' => 'rawSql', 'value' => 'x']]]]]);
	}

	public function testRejectsTooManyRules(): void {
		$rules = [];
		for ($i = 0; $i < 21; $i++) {
			$rules[] = ['field' => 'format', 'op' => 'is', 'value' => 'epub'];
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->e->validate(['groups' => [['rules' => $rules]]]);
	}

	public function testRejectsEmptyDocumentAndBadMatch(): void {
		foreach ([
			[],
			['groups' => []],
			['match' => 'xor', 'groups' => [['rules' => [['field' => 'format', 'op' => 'is', 'value' => 'epub']]]]],
			['groups' => [['rules' => []]]],
		] as $bad) {
			try {
				$this->e->validate($bad);
				self::fail('should reject ' . json_encode($bad));
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}
}
