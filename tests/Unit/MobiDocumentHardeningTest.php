<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\MobiDocument;
use PHPUnit\Framework\TestCase;

/**
 * Hostile-input pass over the MOBI container parser. Any PHP notice/warning
 * fails the test through PHPUnit's error handler, so "parses garbage safely"
 * is asserted, not assumed.
 */
final class MobiDocumentHardeningTest extends TestCase
{
	private string $fixture;

	protected function setUp(): void
	{
		$bytes = file_get_contents(__DIR__ . '/../fixtures/sample.mobi');
		$this->assertIsString($bytes);
		$this->fixture = $bytes;
	}

	public function testEveryTruncationIsSafe(): void
	{
		$length = strlen($this->fixture);
		for ($cut = 1; $cut < $length; $cut += 53) {
			try {
				$doc = MobiDocument::open(substr($this->fixture, 0, $cut));
				// A cut may still contain a complete container; exercise it.
				foreach ($doc->toc() as $entry) {
					$doc->chapter($entry['href']);
				}
			} catch (\InvalidArgumentException $e) {
				$this->assertContains($e->getMessage(), ['not_mobi', 'corrupt', 'compression_unsupported', 'kf8_unsupported', 'drm'], 'unexpected rejection reason at cut ' . $cut);
			}
		}
	}

	public function testRandomByteMutationsNeverEscapeTheBoundedParser(): void
	{
		mt_srand(20261219);
		$length = strlen($this->fixture);
		for ($round = 0; $round < 250; $round++) {
			$mutated = $this->fixture;
			$edits = 1 + ($round % 4);
			for ($i = 0; $i < $edits; $i++) {
				$mutated[mt_rand(0, $length - 1)] = chr(mt_rand(0, 255));
			}
			try {
				$doc = MobiDocument::open($mutated);
				foreach ($doc->toc() as $entry) {
					$doc->chapter($entry['href']);
				}
			} catch (\InvalidArgumentException) {
				// Rejected with a named reason: the only allowed failure.
			}
		}
		$this->addToAssertionCount(1);
	}

	public function testLyingRecordCountIsRejected(): void
	{
		$bytes = $this->fixture;
		$bytes[76] = "\xff";
		$bytes[77] = "\xff"; // 65535 records claimed in a 10 KB file
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('corrupt');
		MobiDocument::open($bytes);
	}

	public function testNonMonotonicOffsetsAreRejected(): void
	{
		$bytes = $this->fixture;
		// Record-list entry 1 starts at 78 + 8 and its offset is the first 4 bytes.
		$bytes[86] = "\x00";
		$bytes[87] = "\x00";
		$bytes[88] = "\x00";
		$bytes[89] = "\x01";
		$this->expectException(\InvalidArgumentException::class);
		MobiDocument::open($bytes);
	}

	public function testUnknownCompressionIsRejectedByName(): void
	{
		$bytes = $this->fixture;
		$offset = unpack('N', substr($bytes, 78, 4))[1] ?? 0;
		$bytes[$offset] = "\x00";
		$bytes[$offset + 1] = "\x63"; // 99
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('compression_unsupported');
		MobiDocument::open($bytes);
	}

	public function testNonImageRecordIsNeverServedAsImage(): void
	{
		$bytes = $this->fixture;
		$count = unpack('n', substr($bytes, 76, 2))[1] ?? 0;
		$offset = unpack('N', substr($bytes, 78, 4))[1] ?? 0;
		// Point "first image" at the text record and make it look like HTML.
		$bytes[$offset + 16 + 92] = "\x00";
		$bytes[$offset + 16 + 93] = "\x00";
		$bytes[$offset + 16 + 94] = "\x00";
		$bytes[$offset + 16 + 95] = "\x01";
		$doc = MobiDocument::open($bytes);
		$this->assertSame([], $doc->images());
		$this->assertGreaterThan(0, $count);
	}
}
