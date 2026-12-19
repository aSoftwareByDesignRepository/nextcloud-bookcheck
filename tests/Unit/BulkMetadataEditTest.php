<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\BulkMetadataEdit;
use PHPUnit\Framework\TestCase;

final class BulkMetadataEditTest extends TestCase {
	public function testTitleLiteralReplaceIsCaseInsensitive(): void {
		$out = BulkMetadataEdit::apply('The Hobbit', ['Tolkien'], 'unread', ['titleFind' => 'the ', 'titleReplace' => '']);
		$this->assertSame('Hobbit', $out['title']);
		$this->assertSame(['title'], $out['changed']);
	}

	public function testTitleReplaceDoesNotInterpretRegex(): void {
		$out = BulkMetadataEdit::apply('C++ (2nd ed.)', [], 'unread', ['titleFind' => '.*', 'titleReplace' => 'X']);
		$this->assertNull($out['title'], 'literal find ".*" must not match everything');
	}

	public function testAddAuthorAppendsAndDedupesCaseInsensitively(): void {
		$out = BulkMetadataEdit::apply('B', ['Anna'], 'unread', ['addAuthor' => 'anna']);
		$this->assertNull($out['authors']);
		$out = BulkMetadataEdit::apply('B', ['Anna'], 'unread', ['addAuthor' => 'Ben']);
		$this->assertSame(['Anna', 'Ben'], $out['authors']);
	}

	public function testReplaceAuthor(): void {
		$out = BulkMetadataEdit::apply('B', ['A', 'B'], 'unread', ['replaceAuthorFrom' => 'a', 'replaceAuthorTo' => 'C']);
		$this->assertSame(['C', 'B'], $out['authors']);
	}

	public function testReplaceAuthorWithEmptyRemoves(): void {
		$out = BulkMetadataEdit::apply('B', ['A', 'B'], 'unread', ['replaceAuthorFrom' => 'A', 'replaceAuthorTo' => '']);
		$this->assertSame(['B'], $out['authors']);
	}

	public function testStatusOnlyChangesWhenValidAndDifferent(): void {
		$this->assertNull(BulkMetadataEdit::apply('B', [], 'unread', ['status' => 'unread'])['status']);
		$this->assertSame('reading', BulkMetadataEdit::apply('B', [], 'unread', ['status' => 'reading'])['status']);
		$this->assertNull(BulkMetadataEdit::apply('B', [], 'unread', ['status' => 'nonsense'])['status']);
	}

	public function testNoOpReturnsNoChangedFields(): void {
		$out = BulkMetadataEdit::apply('B', ['A'], 'unread', ['titleFind' => 'zzz', 'addAuthor' => 'A']);
		$this->assertSame([], $out['changed']);
		$this->assertNull($out['title']);
		$this->assertNull($out['authors']);
		$this->assertNull($out['status']);
	}
}
