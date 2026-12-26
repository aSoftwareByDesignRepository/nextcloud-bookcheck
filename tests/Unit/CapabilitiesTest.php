<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Capabilities;
use OCA\BookCheck\Service\SettingsService;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/**
 * FM-19 / AC-19-6: the public capabilities roster is booleans and limits only,
 * with every compiled integration flag present exactly once.
 */
final class CapabilitiesTest extends TestCase
{
	public function testRosterIsCompleteAndLeaksNoSecrets(): void
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getBool')->willReturn(false);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.1.0');
		$apps->method('isEnabledForUser')->willReturn(false);

		$caps = (new Capabilities($settings, $apps))->getCapabilities();

		self::assertArrayHasKey('bookcheck', $caps);
		$b = $caps['bookcheck'];
		foreach (['opdsEnabled', 'collectionSharingEnabled', 'conversionEnabled', 'agentEnabled', 'aiEnabled', 'ttsEnabled'] as $flag) {
			self::assertFalse($b[$flag], $flag . ' must be a boolean OFF state, not hidden by CSS');
		}
		self::assertFalse($b['siblings']['learncheck']);
		self::assertFalse($b['siblings']['audiocheck']);
		self::assertSame(['version', 'formats', 'readerFormats', 'maxUploadMb', 'opdsEnabled', 'collectionSharingEnabled', 'conversionEnabled', 'agentEnabled', 'aiEnabled', 'ttsEnabled', 'companion', 'siblings', 'check'], array_keys($b));
		// FM-17.9: every format the server can render is advertised with its mode.
		$modes = [];
		foreach ($b['readerFormats'] as $entry) {
			self::assertSame(['format', 'reader'], array_keys($entry));
			$modes[$entry['format']] = $entry['reader'];
		}
		self::assertSame('reflowable', $modes['epub']);
		self::assertSame('comic', $modes['cbz']);
		self::assertSame('pdf', $modes['pdf']);
		self::assertSame('fallback', $modes['azw3']);
		$json = (string)json_encode($caps);
		foreach (['token', 'secret', 'password', 'apiKey', 'provider'] as $forbidden) {
			self::assertStringNotContainsStringIgnoringCase($forbidden, $json);
		}
	}

	public function testSiblingPresenceIsProbedNotHardcoded(): void
	{
		$settings = $this->createMock(SettingsService::class);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.1.0');
		$apps->method('isEnabledForUser')->willReturnCallback(fn(string $id): bool => $id === 'learncheck');

		$b = (new Capabilities($settings, $apps))->getCapabilities()['bookcheck'];
		self::assertTrue($b['siblings']['learncheck']);
		self::assertFalse($b['siblings']['audiocheck']);
	}
}
