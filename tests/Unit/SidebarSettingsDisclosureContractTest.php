<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Contract: the sidebar settings group is one native disclosure row.
 *
 * Regression guard: it used to be a JS-created <button>, which Nextcloud
 * core's `button:not(...)` rule outranked and repainted as a shrink-wrapped
 * blue button. A <details>/<summary> row has no competing core chrome, is
 * keyboard-operable for free and keeps working without JavaScript.
 */
final class SidebarSettingsDisclosureContractTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = dirname(__DIR__, 2);
	}

	public function testSidebarUsesNativeDetailsDisclosure(): void
	{
		$template = (string)file_get_contents($this->root . '/templates/common/navigation.php');
		$this->assertStringContainsString('<details class="bkc-nav__disclosure"', $template);
		$this->assertStringContainsString('<summary class="bkc-nav__disclosure-toggle">', $template);
		$this->assertStringContainsString('id="bkc-nav-settings"', $template);
		$this->assertStringContainsString('aria-labelledby="bkc-nav-settings"', $template);
		$this->assertStringContainsString('bkc-nav__disclosure-chevron" aria-hidden="true"', $template);
		// One owner: the old JS enhancer must not come back alongside details.
		$js = (string)file_get_contents($this->root . '/js/app.js');
		$this->assertStringNotContainsString('enhanceSettingsNav', $js);
	}

	public function testDisclosureOpensOnTheActiveSettingsPage(): void
	{
		$template = (string)file_get_contents($this->root . '/templates/common/navigation.php');
		$openPos = strpos($template, '<?php if ($settingsOpen): ?> open<?php endif; ?>');
		$listPos = strpos($template, '<?php $renderItems($settingsItems); ?>');
		$this->assertNotFalse($openPos);
		$this->assertNotFalse($listPos);
		$this->assertTrue($openPos < $listPos, 'the open state must wrap the settings list');
		$this->assertStringContainsString("\$settingsItem['active']", $template);
	}

	public function testCssPinsTheChevronAndHonoursAccessibilityFloors(): void
	{
		$css = (string)file_get_contents($this->root . '/css/app.css');
		$this->assertStringContainsString('.bkc-nav__disclosure-toggle', $css);
		$this->assertStringContainsString('margin-inline-start: auto', $css);
		$this->assertStringContainsString('min-height: var(--bkc-touch-lg, 48px)', $css);
		$this->assertStringContainsString(':focus-visible', $css);
		$this->assertStringContainsString('prefers-reduced-motion', $css);
		// The old single-class button styling must not linger.
		$this->assertStringNotContainsString('.bkc-nav__disclosure:hover', $css);
	}
}
