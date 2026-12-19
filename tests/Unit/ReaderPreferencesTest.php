<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\ReaderPreferences;
use PHPUnit\Framework\TestCase;

/**
 * FM-05 / AC-05-6: reader preference validation.
 */
final class ReaderPreferencesTest extends TestCase
{
	private ReaderPreferences $p;

	protected function setUp(): void
	{
		$this->p = new ReaderPreferences();
	}

	public function testDefaults(): void
	{
		self::assertSame(ReaderPreferences::DEFAULTS, $this->p->validate([]));
	}

	public function testValidValues(): void
	{
		$out = $this->p->validate(['theme' => 'sepia', 'fontSize' => 20, 'lineHeight' => 1.8, 'fontFamily' => 'sans', 'justify' => '1']);
		self::assertSame('sepia', $out['theme']);
		self::assertSame(20, $out['fontSize']);
		self::assertSame(1.8, $out['lineHeight']);
		self::assertSame('sans', $out['fontFamily']);
		self::assertTrue($out['justify']);
	}

	public function testBoundsAreEnforced(): void
	{
		foreach ([
			['theme' => 'neon'],
			['fontSize' => 13],
			['fontSize' => 29],
			['fontSize' => 'big'],
			['lineHeight' => 1.1],
			['lineHeight' => 2.1],
			['fontFamily' => 'comic'],
		] as $bad) {
			try {
				$this->p->validate($bad);
				self::fail('should reject ' . json_encode($bad));
			} catch (\InvalidArgumentException $e) {
				self::assertSame(array_key_first($bad), $e->getMessage());
			}
		}
	}

	public function testStoredCorruptValueFallsBackToDefaults(): void
	{
		self::assertSame(ReaderPreferences::DEFAULTS, $this->p->fromStored(['fontSize' => 'huge', 'theme' => 'neon']));
		self::assertSame('dark', $this->p->fromStored(['theme' => 'dark'])['theme']);
	}
}
