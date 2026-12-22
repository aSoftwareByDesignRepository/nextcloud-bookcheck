<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\IconCatalog;
use OCA\BookCheck\Service\SettingsSectionCatalog;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Roster equality: the catalog, the settings template and the routes must
 * describe the same set of sections.
 */
final class SettingsSectionCatalogTest extends TestCase
{
	private SettingsSectionCatalog $catalog;
	private IL10N $l;

	protected function setUp(): void
	{
		$this->catalog = new SettingsSectionCatalog();
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$this->l = $l;
	}

	public function testDefaultSectionExists(): void
	{
		$this->assertTrue($this->catalog->isSection(SettingsSectionCatalog::DEFAULT_SECTION));
	}

	public function testSectionRosterIsExact(): void
	{
		// Pins the roster: a section silently dropped from the catalog would
		// otherwise fall back to the default page (found 2026-12-22, email).
		self::assertSame(
			['reading', 'library', 'privacy', 'access', 'sharing', 'opds', 'conversion', 'dock', 'metadata', 'kobo', 'koreader', 'hardcover', 'email', 'requests', 'ai', 'agent'],
			SettingsSectionCatalog::SECTIONS,
		);
	}

	public function testAdminSectionsAreASubsetOfSections(): void
	{
		foreach (SettingsSectionCatalog::ADMIN_SECTIONS as $section) {
			$this->assertContains($section, SettingsSectionCatalog::SECTIONS, $section);
		}
	}

	public function testEverySectionHasADistinctLabelAndHelp(): void
	{
		$labels = [];
		foreach (SettingsSectionCatalog::SECTIONS as $section) {
			$label = $this->catalog->label($this->l, $section);
			$this->assertNotSame('Settings', $label, 'no default label for ' . $section);
			$this->assertNotContains($label, $labels, 'duplicate label ' . $label);
			$labels[] = $label;
			$this->assertNotSame('BookCheck settings.', $this->catalog->help($this->l, $section), 'no default help for ' . $section);
		}
	}

	public function testUnknownSectionIsRejected(): void
	{
		$this->assertFalse($this->catalog->isSection('nope'));
		$this->assertFalse($this->catalog->requiresAdmin('nope'));
	}

	public function testEverySectionHasADistinctExistingIcon(): void
	{
		$fallback = IconCatalog::render('__definitely_missing__');
		$seen = [];
		foreach (SettingsSectionCatalog::SECTIONS as $section) {
			$icon = $this->catalog->icon($section);
			$this->assertNotSame($fallback, IconCatalog::render($icon), 'unknown icon ' . $icon . ' for ' . $section);
			$this->assertNotContains($icon, $seen, 'duplicate icon ' . $icon);
			$seen[] = $icon;
		}
	}

	public function testSettingsTemplateHandlesEveryCatalogSection(): void
	{
		$template = (string)file_get_contents(dirname(__DIR__, 2) . '/templates/pages/settings.php');
		foreach (SettingsSectionCatalog::SECTIONS as $section) {
			$handled = str_contains($template, "\$section === '" . $section . "'")
				|| str_contains($template, "'" . $section . "' =>");
			$this->assertTrue($handled, 'templates/pages/settings.php has no branch for ' . $section);
		}
	}

	public function testPageControllerUsesTheCatalog(): void
	{
		$php = (string)file_get_contents(dirname(__DIR__, 2) . '/lib/Controller/PageController.php');
		$this->assertStringContainsString('SettingsSectionCatalog::SECTIONS', $php);
		$this->assertStringContainsString('requiresAdmin', $php);
		$this->assertStringContainsString('page.getTheApp', $php);
		$this->assertStringContainsString("'get-the-app'", $php);
	}
}
