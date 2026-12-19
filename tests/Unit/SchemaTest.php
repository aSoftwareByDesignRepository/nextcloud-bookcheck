<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Migration\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase {
	public function testTableNamesUseBkcPrefix(): void {
		foreach (Schema::tableNames() as $name) {
			$this->assertStringStartsWith('bkc_', $name);
			$this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $name);
		}
	}

	public function testCoreTablesPresent(): void {
		$names = Schema::tableNames();
		foreach (['bkc_libraries','bkc_user_books','bkc_file_meta','bkc_progress','bkc_annotations','bkc_audit'] as $required) {
			$this->assertContains($required, $names);
		}
	}
}
