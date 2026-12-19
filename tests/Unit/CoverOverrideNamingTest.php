<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\CoverOverrideService;
use PHPUnit\Framework\TestCase;

final class CoverOverrideNamingTest extends TestCase {
	public function testMimeAllowlist(): void {
		$this->assertSame('jpg', CoverOverrideService::extensionForMime('image/jpeg'));
		$this->assertSame('png', CoverOverrideService::extensionForMime('IMAGE/PNG'));
		$this->assertNull(CoverOverrideService::extensionForMime('image/svg+xml'));
		$this->assertNull(CoverOverrideService::extensionForMime('text/html'));
	}

	public function testBaseNameIsStablePerUserAndBookAndPathSafe(): void {
		$a = CoverOverrideService::baseName('alice/../x', 7);
		$this->assertSame($a, CoverOverrideService::baseName('alice/../x', 7));
		$this->assertNotSame($a, CoverOverrideService::baseName('bob', 7));
		$this->assertNotSame($a, CoverOverrideService::baseName('alice/../x', 8));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $a);
	}
}
