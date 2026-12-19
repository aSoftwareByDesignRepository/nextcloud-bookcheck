<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReadingProofMapper;
use PHPUnit\Framework\TestCase;

/**
 * FM-18 / AC-18-4 / C4: proof field allowlist.
 */
final class ReadingProofMapperTest extends TestCase
{
	private ReadingProofMapper $m;

	protected function setUp(): void
	{
		$this->m = new ReadingProofMapper();
	}

	private function progress(array $overrides = []): array
	{
		return array_merge([
			'percent' => 50.0,
			'status' => 'reading',
			'finishedAt' => null,
			'bookId' => 1,
			'locator' => ['cfi' => 'secret-position'],
		], $overrides);
	}

	public function testBelowThresholdIsIncomplete(): void
	{
		$proof = $this->m->map('bkc1.ref', $this->progress(['percent' => 89.9]), null, 90.0);
		self::assertFalse($proof['completed']);
		self::assertNull($proof['completedAt']);
		self::assertSame(89.9, $proof['progressPercent']);
	}

	public function testAtThresholdCompletes(): void
	{
		$proof = $this->m->map('bkc1.ref', $this->progress(['percent' => 90.0, 'finishedAt' => 1700000000]), null, 90.0);
		self::assertTrue($proof['completed']);
		self::assertSame('2023-11-14T22:13:20Z', $proof['completedAt']);
	}

	public function testFinishedStatusCompletesRegardlessOfPercent(): void
	{
		$proof = $this->m->map('bkc1.ref', $this->progress(['percent' => 40.0, 'status' => 'read']), null, 90.0);
		self::assertTrue($proof['completed']);
	}

	public function testNullProgressIsZeroNotFakeCompletion(): void
	{
		$proof = $this->m->map('bkc1.ref', null, null);
		self::assertSame(0.0, $proof['progressPercent']);
		self::assertFalse($proof['completed']);
		self::assertSame('unread', $proof['status']);
		self::assertNull($proof['assignmentRef']);
	}

	public function testPercentIsClamped(): void
	{
		self::assertSame(100.0, $this->m->map('r', $this->progress(['percent' => 140]), null)['progressPercent']);
		self::assertSame(0.0, $this->m->map('r', $this->progress(['percent' => -5]), null)['progressPercent']);
	}

	public function testProofContainsOnlyAllowlistedFields(): void
	{
		$proof = $this->m->map('bkc1.ref', $this->progress(), ['id' => 'assignment-7']);
		self::assertSame(ReadingProofMapper::PROOF_FIELDS, array_keys($proof));
		self::assertTrue($this->m->containsOnlyAllowlistedFields($proof));
		self::assertSame('assignment-7', $proof['assignmentRef']);
		self::assertArrayNotHasKey('locator', $proof);
		self::assertArrayNotHasKey('bookId', $proof);
	}

	public function testAllowlistRejectsForeignFields(): void
	{
		self::assertFalse($this->m->containsOnlyAllowlistedFields([
			'progressPercent' => 10,
			'annotationText' => 'private',
		]));
		self::assertFalse($this->m->containsOnlyAllowlistedFields(['deviceId' => 'x']));
		self::assertTrue($this->m->containsOnlyAllowlistedFields(['completed' => false]));
	}
}
