<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Service\OutboundHttpClient;
use OCA\BookCheck\Service\PreferenceService;
use OCA\BookCheck\Service\SecretCipher;
use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Service\TtsService;
use OCP\Files\IAppData;
use OCP\IDBConnection;
use OCP\TaskProcessing\IManager;
use PHPUnit\Framework\TestCase;

final class TtsServiceTest extends TestCase
{
	/** @var array<string,string> */
	private array $stored = [];

	private function service(?SettingsService $settings = null, ?PreferenceService $prefs = null): TtsService
	{
		if ($settings === null) {
			$settings = $this->settingsMock();
		}
		return new TtsService(
			$settings,
			$this->createMock(SecretCipher::class),
			$this->createMock(OutboundHttpClient::class),
			$this->createMock(IManager::class),
			$prefs ?? $this->createMock(PreferenceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IAppData::class),
		);
	}

	private function settingsMock(): SettingsService
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getString')->willReturnCallback(fn(string $key, string $default = ''): string => $this->stored[$key] ?? $default);
		$settings->method('setString')->willReturnCallback(function (string $key, string $value): void {
			$this->stored[$key] = $value;
		});
		$settings->method('getBool')->willReturnCallback(fn(string $key, bool $default = false): bool => $this->stored[$key] ?? $default);
		return $settings;
	}

	public function testVoicesAreNormalizedAndDefaultsUsed(): void
	{
		$this->stored['tts_voices_json'] = json_encode([
			['id' => 'v1', 'name' => 'Voice 1', 'language' => 'de'],
			['id' => 'bad id!'],
			['id' => ''],
			'v3',
		]);
		$voices = $this->service()->voices();
		self::assertSame(['v1', 'badid', 'v3'], array_column($voices, 'id'));
	}

	public function testEmptyRosterFallsBackToDefault(): void
	{
		$this->stored['tts_voices_json'] = '[]';
		self::assertSame(TtsService::DEFAULT_VOICES, $this->service()->voices());
	}

	public function testHttpsProviderUrlIsAcceptedAndKeyEncrypted(): void
	{
		$settings = $this->settingsMock();
		$cipher = $this->createMock(SecretCipher::class);
		$cipher->expects($this->once())->method('encrypt')->with('secret-key')->willReturn('ciphertext');
		$service = new TtsService($settings, $cipher, $this->createMock(OutboundHttpClient::class), $this->createMock(IManager::class), $this->createMock(PreferenceService::class), $this->createMock(IDBConnection::class), $this->createMock(IAppData::class));
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn(true);
		$service->saveAdminSettings('admin', ['providerUrl' => 'https://tts.example.org/v1', 'apiKey' => 'secret-key', 'model' => 'kokoro'], $access);
		self::assertSame('https://tts.example.org/v1', $this->stored['tts_provider_url']);
		self::assertSame('ciphertext', $this->stored['tts_api_key']);
		self::assertSame('kokoro', $this->stored['tts_model']);
	}

	public function testInvalidProviderUrlIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		$service = $this->service();
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn(true);
		$service->saveAdminSettings('admin', ['providerUrl' => 'ftp://tts.example.org'], $access);
	}

	public function testHttpIsOnlyAllowedForLocalhost(): void
	{
		$service = $this->service();
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn(true);
		$service->saveAdminSettings('admin', ['providerUrl' => 'http://localhost:8880/v1'], $access);
		self::assertSame('http://localhost:8880/v1', $this->stored['tts_provider_url']);
		$this->expectException(ValidationException::class);
		$service->saveAdminSettings('admin', ['providerUrl' => 'http://tts.example.org'], $access);
	}

	public function testNonAdminCannotSaveSettings(): void
	{
		$this->expectException(\OCA\BookCheck\Exception\ForbiddenException::class);
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn(false);
		$this->service()->saveAdminSettings('reader', ['enabled' => true], $access);
	}

	public function testDefaultVoiceMustBeInTheRoster(): void
	{
		$this->expectException(ValidationException::class);
		$service = $this->service();
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn(true);
		$service->saveAdminSettings('admin', ['defaultVoice' => 'not-in-roster'], $access);
	}

	public function testUserPrefsClampSpeedAndValidateVoice(): void
	{
		$this->stored['tts_voices_json'] = json_encode([['id' => 'v1'], ['id' => 'v2']]);
		$prefs = $this->createMock(PreferenceService::class);
		$prefs->method('getJson')->willReturn(['voice' => 'v2', 'speed' => 9.0]);
		$service = $this->service(null, $prefs);
		$result = $service->userPrefs('reader');
		self::assertSame('v2', $result['voice']);
		self::assertSame(4.0, $result['speed']);

		$this->expectException(ValidationException::class);
		$service->saveUserPrefs('reader', ['voice' => 'unknown']);
	}

	public function testRequestSpeechSendsOnlyTextVoiceSpeedAndModel(): void
	{
		$settings = $this->settingsMock();
		$this->stored['tts_api_key'] = 'stored-ciphertext';
		$cipher = $this->createMock(SecretCipher::class);
		$cipher->method('decrypt')->with('stored-ciphertext')->willReturn('secret');
		$http = $this->createMock(OutboundHttpClient::class);
		$http->expects($this->once())->method('request')->with(
			'POST',
			'https://tts.example.org/v1/audio/speech',
			['tts.example.org'],
			$this->callback(fn(array $headers): bool => $headers['Authorization'] === 'Bearer secret'),
			$this->callback(function (string $body): bool {
				$decoded = json_decode($body, true);
				return $decoded['input'] === 'Hello' && $decoded['voice'] === 'v1' && $decoded['speed'] === 1.5 && $decoded['model'] === 'kokoro'
					&& !isset($decoded['userId']) && !isset($decoded['annotations']);
			}),
			25000000,
			false,
		)->willReturn(['status' => 200, 'body' => 'MP3DATA', 'headers' => ['content-type' => 'audio/mpeg']]);
		$service = new TtsService($settings, $cipher, $http, $this->createMock(IManager::class), $this->createMock(PreferenceService::class), $this->createMock(IDBConnection::class), $this->createMock(IAppData::class));
		$result = $service->requestSpeech('https://tts.example.org/v1', 'kokoro', 'v1', 1.5, 'Hello');
		self::assertSame(['MP3DATA', 'audio/mpeg', 'provider'], $result);
	}

	public function testRequestSpeechRejectsHttpErrorsAndNonAudio(): void
	{
		$settings = $this->settingsMock();
		$cipher = $this->createMock(SecretCipher::class);
		$http = $this->createMock(OutboundHttpClient::class);
		$http->method('request')->willReturn(['status' => 500, 'body' => 'boom', 'headers' => []]);
		$service = new TtsService($settings, $cipher, $http, $this->createMock(IManager::class), $this->createMock(PreferenceService::class), $this->createMock(IDBConnection::class), $this->createMock(IAppData::class));
		try {
			$service->requestSpeech('https://tts.example.org/v1', 'm', 'v1', 1.0, 'Hello');
			self::fail('expected an exception');
		} catch (\RuntimeException $e) {
			self::assertSame('tts_provider_error', $e->getMessage());
		}

		$http2 = $this->createMock(OutboundHttpClient::class);
		$http2->method('request')->willReturn(['status' => 200, 'body' => 'not audio', 'headers' => ['content-type' => 'text/plain']]);
		$service2 = new TtsService($settings, $cipher, $http2, $this->createMock(IManager::class), $this->createMock(PreferenceService::class), $this->createMock(IDBConnection::class), $this->createMock(IAppData::class));
		$this->expectException(\RuntimeException::class);
		$service2->requestSpeech('https://tts.example.org/v1', 'm', 'v1', 1.0, 'Hello');
	}
}
