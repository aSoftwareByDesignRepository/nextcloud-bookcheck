<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the l10n contract that broke once: the JSON catalogs are the source
 * of truth for PHP, but the browser only reads the generated JS bundles. A
 * missing/stale bundle silently renders English (or wrong plurals) in the UI.
 */
final class L10nCatalogTest extends TestCase {
	/** @var array<string,string> */
	private array $en;
	/** @var array<string,string> */
	private array $de;

	protected function setUp(): void {
		$en = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/en.json'), true, 512, JSON_THROW_ON_ERROR);
		$de = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/de.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->en = $en['translations'];
		$this->de = $de['translations'];
	}

	public function testCatalogKeyParity(): void {
		$missingInDe = array_diff(array_keys($this->en), array_keys($this->de));
		$missingInEn = array_diff(array_keys($this->de), array_keys($this->en));
		$this->assertSame([], array_values($missingInDe), 'keys missing in de.json');
		$this->assertSame([], array_values($missingInEn), 'keys missing in en.json');
	}

	public function testPlaceholderParity(): void {
		$pattern = '/%(?:\d+\$)?[sd]|%n|\{\w+\}/';
		foreach ($this->en as $key => $english) {
			$german = $this->de[$key] ?? '';
			preg_match_all($pattern, $english, $a);
			preg_match_all($pattern, $german, $b);
			sort($a[0]);
			sort($b[0]);
			$this->assertSame($a[0], $b[0], 'placeholder mismatch for: ' . $key);
		}
	}

	public function testJsBundlesContainEveryCatalogKey(): void {
		foreach (['en', 'de'] as $lang) {
			$js = (string)file_get_contents(__DIR__ . '/../../l10n/' . $lang . '.js');
			$this->assertStringContainsString('OC.L10N.register(', $js);
			$catalog = $lang === 'en' ? $this->en : $this->de;
			foreach (array_keys($catalog) as $key) {
				$this->assertStringContainsString(
					json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' : ',
					$js,
					$lang . '.js is stale: missing ' . $key
				);
			}
		}
	}

	public function testGermanPluralFormsAreRegistered(): void {
		$js = (string)file_get_contents(__DIR__ . '/../../l10n/de.js');
		$this->assertStringContainsString('_%n book_::_%n books_', $js);
		$this->assertStringContainsString('nplurals=2; plural=(n != 1);', $js);
	}
}
