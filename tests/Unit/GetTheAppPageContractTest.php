<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Support\MobileAppLinks;
use PHPUnit\Framework\TestCase;

/**
 * Contract: Get the App nav + route + template + external-link safety.
 *
 * The Play listing does not exist yet (verified 2026-12-19: HTTP 404), so the
 * page must never render a store button until the constant flips.
 */
final class GetTheAppPageContractTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = dirname(__DIR__, 2);
	}

	public function testRouteAndControllerExist(): void
	{
		$routes = (string)file_get_contents($this->root . '/appinfo/routes.php');
		$this->assertStringContainsString('page#getTheApp', $routes);
		$this->assertStringContainsString("'/get-the-app'", $routes);

		$php = (string)file_get_contents($this->root . '/lib/Controller/PageController.php');
		$this->assertStringContainsString('function getTheApp(', $php);
		$this->assertStringContainsString('MobileAppLinks', $php);
		$this->assertStringContainsString('bookcheck.page.getTheApp', $php);
		$this->assertStringContainsString("'get-the-app'", $php);
	}

	public function testNavItemIsVisibleToEverybody(): void
	{
		$php = (string)file_get_contents($this->root . '/lib/Controller/PageController.php');
		$navPos = strpos($php, "navItem('get-the-app'");
		$this->assertNotFalse($navPos);
		// The Account group is built unconditionally (no isAppAdmin guard around it).
		$window = substr($php, max(0, $navPos - 700), 900);
		$this->assertStringNotContainsString('isAppAdmin', $window);
	}

	public function testTemplateLinksAreHttpsAndOpenSafely(): void
	{
		$template = (string)file_get_contents($this->root . '/templates/pages/get-the-app.php');
		$this->assertStringContainsString("rel=\"noopener noreferrer\"", $template);
		$this->assertStringContainsString('target="_blank"', $template);
		$this->assertStringContainsString('str_starts_with($playStoreUrl, \'https://play.google.com/\')', $template);
		$this->assertStringContainsString('(opens in a new tab)', $template);
		// The store anchor lives inside the "listed" branch.
		$listedPos = strpos($template, 'if ($listed && $playStoreUrl !== \'\')');
		$anchorPos = strpos($template, 'bkc-get-app__store');
		$elsePos = strpos($template, '<?php else: ?>');
		$this->assertNotFalse($listedPos);
		$this->assertNotFalse($anchorPos);
		$this->assertNotFalse($elsePos);
		$this->assertTrue($listedPos < $anchorPos && $anchorPos < $elsePos, 'store button must only render when listed');
	}

	public function testPlayStoreLinkIsHiddenWhileTheListingIsMissing(): void
	{
		$links = new MobileAppLinks();
		$this->assertFalse($links->playListed());
		$this->assertNull($links->playStoreUrl());
		$this->assertSame('de.softwarebydesign.bookcheck', $links->playStorePackageId());
	}

	public function testAppsPageUrlIsLanguageAwareAndStatic(): void
	{
		$links = new MobileAppLinks();
		$this->assertSame(MobileAppLinks::SITE_ORIGIN . '/en/apps.html', $links->appsPageUrl('en'));
		$this->assertSame(MobileAppLinks::SITE_ORIGIN . '/de/apps.html', $links->appsPageUrl('de_DE'));
	}
}
