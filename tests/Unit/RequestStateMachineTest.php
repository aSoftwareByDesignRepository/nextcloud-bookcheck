<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\RequestStateMachine;
use PHPUnit\Framework\TestCase;

/**
 * FM-16 / §5.7: request transitions and role rules.
 */
final class RequestStateMachineTest extends TestCase
{
	private RequestStateMachine $m;

	protected function setUp(): void
	{
		$this->m = new RequestStateMachine();
	}

	public function testAllElevenStatesAreDeclared(): void
	{
		self::assertCount(11, RequestStateMachine::STATES);
		self::assertSame(RequestStateMachine::STATES, array_values(array_unique(RequestStateMachine::STATES)));
		foreach (RequestStateMachine::STATES as $state) {
			self::assertSame($this->m->allowedFrom($state), $this->m->allowedFrom($state));
		}
	}

	public function testSettledStatesAreTerminal(): void
	{
		foreach (RequestStateMachine::SETTLED as $state) {
			self::assertTrue($this->m->isSettled($state), $state);
			self::assertSame([], $this->m->allowedFrom($state), $state);
		}
		self::assertFalse($this->m->isSettled(RequestStateMachine::PENDING));
	}

	public function testHappyAcquisitionPath(): void
	{
		$path = ['pending', 'approved', 'searching', 'grabbed', 'downloading', 'importing', 'available'];
		for ($i = 0; $i < count($path) - 1; $i++) {
			self::assertTrue($this->m->canTransition($path[$i], $path[$i + 1]), $path[$i] . '→' . $path[$i + 1]);
		}
	}

	public function testIllegalJumpsFail(): void
	{
		self::assertFalse($this->m->canTransition('pending', 'available'));
		self::assertFalse($this->m->canTransition('available', 'pending'));
		self::assertFalse($this->m->canTransition('pending', 'grabbed'));
		self::assertFalse($this->m->canTransition('unknown', 'pending'));
	}

	public function testNeedsReviewCanBeResolvedOrDiscarded(): void
	{
		foreach (['available', 'rejected', 'failed', 'cancelled'] as $to) {
			self::assertTrue($this->m->canTransition('needs_review', $to), $to);
		}
	}

	public function testOwnerMayOnlyCancel(): void
	{
		self::assertTrue($this->m->canRoleTransition('owner', 'pending', 'cancelled'));
		self::assertFalse($this->m->canRoleTransition('owner', 'pending', 'approved'));
		self::assertFalse($this->m->canRoleTransition('owner', 'approved', 'searching'));
		self::assertFalse($this->m->canRoleTransition('owner', 'available', 'cancelled'), 'settled is immutable');
	}

	public function testModeratorMayRunGraphEdges(): void
	{
		self::assertTrue($this->m->canRoleTransition('moderator', 'pending', 'approved'));
		self::assertTrue($this->m->canRoleTransition('moderator', 'pending', 'rejected'));
		self::assertTrue($this->m->canRoleTransition('moderator', 'needs_review', 'available'));
		self::assertFalse($this->m->canRoleTransition('moderator', 'available', 'pending'), 'graph still wins');
	}

	public function testSystemAdvancesAcquisitionOnly(): void
	{
		self::assertTrue($this->m->canRoleTransition('system', 'approved', 'searching'));
		self::assertTrue($this->m->canRoleTransition('system', 'importing', 'available'));
		self::assertFalse($this->m->canRoleTransition('system', 'pending', 'approved'));
		self::assertFalse($this->m->canRoleTransition('system', 'importing', 'rejected'));
	}

	public function testOutcomeKeysAreNamespaced(): void
	{
		self::assertSame('requests.state.available', $this->m->outcomeKey('available'));
	}
}
