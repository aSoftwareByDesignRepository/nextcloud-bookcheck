<?php

declare(strict_types=1);

namespace OCA\BookCheck;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Util\ReaderFormat;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;
use OCP\IURLGenerator;

/**
 * FM-19 / AC-19-6: public capabilities for the companion and other clients.
 * Booleans and limits only: never secrets, token values or provider config.
 */
class Capabilities implements ICapability
{
	public function __construct(
		private SettingsService $settings,
		private IAppManager $appManager,
		private ?IURLGenerator $urlGenerator = null,
	) {
	}

	/** @return list<array{format:string,reader:string}> */
	public static function readerFormats(): array
	{
		$out = [];
		foreach (ReaderFormat::MODES as $format => $mode) {
			$out[] = ['format' => $format, 'reader' => $mode];
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	public function getCapabilities(): array
	{
		return [
			'bookcheck' => [
				'version' => $this->appManager->getAppVersion(Application::APP_ID),
				'formats' => ['epub', 'kepub', 'mobi', 'azw3', 'azw', 'fb2', 'pdf', 'djvu', 'cbz', 'cbr', 'cb7'],
				// One roster for every client: the companion must never guess a
				// format's offline tier from its extension.
				'readerFormats' => self::readerFormats(),
				'maxUploadMb' => 4096,
				'opdsEnabled' => $this->settings->getBool('opds_enabled', false),
				'collectionSharingEnabled' => $this->settings->getBool('collection_sharing_enabled', false),
				'conversionEnabled' => $this->settings->getBool('conversion_enabled', false),
				'agentEnabled' => false,
				'aiEnabled' => false,
				'ttsEnabled' => false,
				'companion' => [
					// The companion is sold as a one-time store purchase; the
					// server advertises no license or seat requirement.
					'minClientVersion' => '1.0.0',
				],
				'siblings' => [
					'learncheck' => $this->appManager->isEnabledForUser('learncheck'),
					'audiocheck' => $this->appManager->isEnabledForUser('audiocheck'),
				],
				'check' => [
					'drive-segments' => [
						'version' => 1,
						'endpoint' => $this->urlGenerator !== null ? $this->urlGenerator->linkToRoute('bookcheck.api.driveSegments') : null,
					],
					'attention' => [
						'version' => 1,
					],
				],
			],
		];
	}
}
