<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReadingStatus;
use PHPUnit\Framework\TestCase;

final class ReadingStatusTest extends TestCase {
	public function testRosterIsUniqueAndValid(): void {
		$this->assertSame(ReadingStatus::ALL, array_values(array_unique(ReadingStatus::ALL)));
		foreach (ReadingStatus::ALL as $status) {
			$this->assertTrue(ReadingStatus::isValid($status));
		}
	}

	public function testUnknownStatusIsRejected(): void {
		$this->assertFalse(ReadingStatus::isValid('finished'));
		$this->assertFalse(ReadingStatus::isValid(''));
		$this->assertFalse(ReadingStatus::isValid('READ'));
	}
}
