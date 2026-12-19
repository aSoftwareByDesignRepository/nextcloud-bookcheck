<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\WorkKey;
use PHPUnit\Framework\TestCase;

final class WorkKeyTest extends TestCase {
	public function testTitleAndAuthorNormalizeTogether(): void {
		$key = new WorkKey();
		$this->assertSame(
			$key->key(null, 'The  Hobbit!', 'J.R.R. Tolkien'),
			$key->key(null, 'the hobbit', 'j r r tolkien'),
		);
		$this->assertNotSame($key->key(null, 'Dune', 'Herbert'), $key->key(null, 'Dune', 'Anderson'));
	}

	public function testNormalizeLowercasesUmlautsAndPunctuation(): void {
		$key = new WorkKey();
		$this->assertSame('gruesse aus koeln', $key->normalize('  Grüße aus Köln!! '));
		$this->assertSame('', $key->normalize('---'));
	}

	public function testValidIsbn13AnchorsTheWork(): void {
		$key = new WorkKey();
		// 9783161484100 has a valid check digit.
		$this->assertSame('isbn:9783161484100', $key->key('978-3-16-148410-0', 'Any title', 'Any author'));
		$this->assertSame($key->key('9783161484100', 'One', 'A'), $key->key('978-3-16-148410-0', 'Two', 'B'));
	}

	public function testInvalidIsbnFallsBackToTitleAuthor(): void {
		$key = new WorkKey();
		$this->assertStringStartsWith('ta:', $key->key('978-3-16-148410-1', 'Dune', 'Herbert'));
		$this->assertStringStartsWith('ta:', $key->key('not-an-isbn', 'Dune', 'Herbert'));
		$this->assertStringStartsWith('ta:', $key->key(null, 'Dune', 'Herbert'));
	}

	public function testPrimaryEditionPrefersHigherPriorityFormat(): void {
		$key = new WorkKey();
		$this->assertSame(2, $key->primaryEditionId([
			['bookId' => 1, 'format' => 'mobi'],
			['bookId' => 2, 'format' => 'epub'],
			['bookId' => 3, 'format' => 'cbz'],
		]));
		$this->assertSame(3, $key->primaryEditionId([
			['bookId' => 3, 'format' => 'unknown'],
		]));
		$this->assertNull($key->primaryEditionId([]));
	}
}
