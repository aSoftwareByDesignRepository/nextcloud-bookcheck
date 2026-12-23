<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ForbiddenException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Migration\Schema;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;

/**
 * FM-21 server TTS.
 *
 * Two provider paths: Nextcloud TaskProcessing `core:text2speech`, or an
 * admin-configured OpenAI-compatible/Kokoro-style endpoint through the single
 * outbound client. Only the text to speak, voice, speed and model are sent -
 * never annotations, progress or account data. Segments are cached in appdata
 * keyed by provider+model+voice+speed+text and re-served only to their owner.
 */
class TtsService
{
	public const TASK_TYPE = 'core:text2speech';
	public const MAX_TEXT = 5000;
	public const CACHE_VERSION = '1';
	public const DEFAULT_SPEED = 1.0;
	public const DEFAULT_VOICES = [
		['id' => 'default', 'name' => 'Default', 'language' => 'en'],
	];

	public function __construct(
		private SettingsService $settings,
		private SecretCipher $cipher,
		private OutboundHttpClient $http,
		private ITaskProcessingManager $taskProcessing,
		private PreferenceService $preferences,
		private IDBConnection $db,
		private IAppData $appData,
	) {
	}

	// -------------------------------------------------------------- config

	/** @return array<string,mixed> */
	public function adminSettings(): array
	{
		return [
			'enabled' => $this->settings->getBool('tts_enabled', false),
			'providerUrl' => $this->settings->getString('tts_provider_url', ''),
			'hasApiKey' => $this->settings->getString('tts_api_key', '') !== '',
			'model' => $this->settings->getString('tts_model', 'tts-1'),
			'voices' => $this->voices(),
			'defaultVoice' => $this->settings->getString('tts_default_voice', 'default'),
			'timeoutSeconds' => (int)$this->settings->getString('tts_timeout_seconds', '30'),
			'monthlyCharCap' => (int)$this->settings->getString('tts_monthly_char_cap', '200000'),
		];
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function saveAdminSettings(string $adminId, array $input, AccessControlService $access): array
	{
		if (!$access->isAppAdmin($adminId)) {
			throw new ForbiddenException('BookCheck app admin access is required.');
		}
		if (array_key_exists('enabled', $input)) {
			$this->settings->setBool('tts_enabled', $this->boolValue($input['enabled']));
		}
		if (array_key_exists('providerUrl', $input)) {
			$url = trim((string)$input['providerUrl']);
			if ($url !== '' && !$this->validProviderUrl($url)) {
				throw new ValidationException('Enter an https URL (or a local http URL) for the TTS provider.', ['providerUrl' => 'invalid']);
			}
			$this->settings->setString('tts_provider_url', $url);
		}
		if (array_key_exists('apiKey', $input)) {
			$key = trim((string)$input['apiKey']);
			if ($key !== '') {
				$this->settings->setString('tts_api_key', $this->cipher->encrypt($key));
			}
		}
		if (array_key_exists('clearApiKey', $input) && $this->boolValue($input['clearApiKey'])) {
			$this->settings->setString('tts_api_key', '');
		}
		if (array_key_exists('model', $input)) {
			$model = trim((string)$input['model']);
			if ($model !== '' && preg_match('/^[A-Za-z0-9._:\/-]{1,128}$/', $model) !== 1) {
				throw new ValidationException('That model name is not supported.', ['model' => 'invalid']);
			}
			$this->settings->setString('tts_model', $model);
		}
		if (array_key_exists('voices', $input)) {
			$this->settings->setString('tts_voices_json', (string)json_encode($this->normalizeVoices($input['voices'])));
		}
		if (array_key_exists('defaultVoice', $input)) {
			$voice = (string)$input['defaultVoice'];
			if (!$this->voiceExists($voice)) {
				throw new ValidationException('Choose a curated voice.', ['defaultVoice' => 'invalid']);
			}
			$this->settings->setString('tts_default_voice', $voice);
		}
		if (array_key_exists('timeoutSeconds', $input)) {
			$value = (int)$input['timeoutSeconds'];
			if ($value < 5 || $value > 300) {
				throw new ValidationException('Enter a timeout between 5 and 300 seconds.', ['timeoutSeconds' => 'invalid']);
			}
			$this->settings->setString('tts_timeout_seconds', (string)$value);
		}
		if (array_key_exists('monthlyCharCap', $input)) {
			$value = (int)$input['monthlyCharCap'];
			if ($value < 0 || $value > 100000000) {
				throw new ValidationException('Enter a monthly character cap.', ['monthlyCharCap' => 'invalid']);
			}
			$this->settings->setString('tts_monthly_char_cap', (string)$value);
		}
		return $this->adminSettings();
	}

	private function validProviderUrl(string $url): bool
	{
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)$parts['host']);
		if ($scheme === 'https') {
			return true;
		}
		return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
	}

	/** @return list<array{id:string,name:string,language:string}> */
	public function voices(): array
	{
		$raw = $this->settings->getString('tts_voices_json', '');
		$decoded = $raw !== '' ? json_decode($raw, true) : null;
		return is_array($decoded) && $decoded !== [] ? $this->normalizeVoices($decoded) : self::DEFAULT_VOICES;
	}

	/** @return list<array{id:string,name:string,language:string}> */
	private function normalizeVoices(mixed $raw): array
	{
		if (!is_array($raw)) {
			return self::DEFAULT_VOICES;
		}
		$out = [];
		foreach (array_slice($raw, 0, 100) as $voice) {
			if (is_string($voice)) {
				$voice = ['id' => $voice, 'name' => $voice];
			}
			if (!is_array($voice)) {
				continue;
			}
			$id = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($voice['id'] ?? '')) ?? '';
			if ($id === '') {
				continue;
			}
			$out[$id] = [
				'id' => $id,
				'name' => mb_substr(trim((string)($voice['name'] ?? $id)), 0, 100),
				'language' => mb_substr(trim((string)($voice['language'] ?? '')), 0, 16),
			];
		}
		return $out === [] ? self::DEFAULT_VOICES : array_values($out);
	}

	private function voiceExists(string $voiceId): bool
	{
		foreach ($this->voices() as $voice) {
			if ($voice['id'] === $voiceId) {
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------ availability

	/** @return array<string,mixed> */
	public function availability(string $userId): array
	{
		$providerUrl = $this->settings->getString('tts_provider_url', '');
		$taskProcessing = $this->hasTaskType($userId);
		$enabled = $this->settings->getBool('tts_enabled', false);
		return [
			'tts' => $enabled && ($providerUrl !== '' || $taskProcessing),
			'enabled' => $enabled,
			'providerConfigured' => $providerUrl !== '',
			'taskProcessing' => $taskProcessing,
			'voices' => $this->voices(),
			'defaultVoice' => $this->settings->getString('tts_default_voice', 'default'),
			'preferences' => $this->userPrefs($userId),
			'reason' => match (true) {
				!$enabled => 'disabled',
				$providerUrl === '' && !$taskProcessing => 'no_provider',
				default => 'available',
			},
		];
	}

	private function hasTaskType(string $userId): bool
	{
		try {
			$types = $this->taskProcessing->getAvailableTaskTypes(false, $userId);
			return isset($types[self::TASK_TYPE]);
		} catch (\Throwable) {
			return false;
		}
	}

	// ------------------------------------------------------------ user prefs

	/** @return array{voice:string,speed:float} */
	public function userPrefs(string $userId): array
	{
		$stored = $this->preferences->getJson($userId, 'tts') ?? [];
		$voice = is_string($stored['voice'] ?? null) && $this->voiceExists($stored['voice']) ? $stored['voice'] : $this->settings->getString('tts_default_voice', 'default');
		$speed = is_numeric($stored['speed'] ?? null) ? max(0.5, min(4.0, (float)$stored['speed'])) : self::DEFAULT_SPEED;
		return ['voice' => $voice, 'speed' => $speed];
	}

	/** @param array<string,mixed> $input @return array{voice:string,speed:float} */
	public function saveUserPrefs(string $userId, array $input): array
	{
		$current = $this->userPrefs($userId);
		if (array_key_exists('voice', $input)) {
			$voice = (string)$input['voice'];
			if (!$this->voiceExists($voice)) {
				throw new ValidationException('Choose a curated voice.', ['voice' => 'invalid']);
			}
			$current['voice'] = $voice;
		}
		if (array_key_exists('speed', $input) && is_numeric($input['speed'])) {
			$current['speed'] = max(0.5, min(4.0, (float)$input['speed']));
		}
		$this->preferences->saveJson($userId, 'tts', $current);
		return $current;
	}

	// ---------------------------------------------------------------- speech

	/**
	 * @return array{path:string,mime:string,cached:bool,engine:string}
	 */
	public function speak(string $userId, string $text, ?string $voice, ?float $speed, ?int $bookId = null, ?string $fileEtag = null): array
	{
		$text = trim($text);
		if ($text === '' || mb_strlen($text) > self::MAX_TEXT) {
			throw new ValidationException('Enter text up to ' . self::MAX_TEXT . ' characters.', ['text' => 'invalid']);
		}
		$availability = $this->availability($userId);
		if (!$availability['tts']) {
			throw new ForbiddenException('Text-to-speech is not available.', ['tts' => 'unavailable']);
		}
		$prefs = $this->userPrefs($userId);
		$voiceId = $voice !== null && $voice !== '' ? $voice : $prefs['voice'];
		if (!$this->voiceExists($voiceId)) {
			throw new ValidationException('Choose a curated voice.', ['voice' => 'invalid']);
		}
		$speed = $speed !== null ? max(0.5, min(4.0, $speed)) : $prefs['speed'];
		$this->assertQuota($userId, mb_strlen($text));

		$providerUrl = $this->settings->getString('tts_provider_url', '');
		$model = $this->settings->getString('tts_model', 'tts-1');
		$cacheKey = hash('sha256', implode('|', [$providerUrl, $model, $voiceId, (string)$speed, $text, self::CACHE_VERSION]));
		$cached = $this->cachedSegment($userId, $cacheKey);
		if ($cached !== null) {
			return $cached;
		}

		if ($providerUrl !== '') {
			[$bytes, $mime, $engine] = $this->requestSpeech($providerUrl, $model, $voiceId, $speed, $text);
		} else {
			[$bytes, $mime, $engine] = $this->synthesizeFromTaskProcessing($userId, $text);
		}
		$path = $this->storeSegment($userId, $cacheKey, $bytes, $mime, $bookId, $fileEtag, $voiceId, $speed);
		$this->recordUsage($userId, mb_strlen($text));
		return ['path' => $path, 'mime' => $mime, 'cached' => false, 'engine' => $engine];
	}

	/**
	 * One bounded call to the admin-configured OpenAI-compatible endpoint.
	 *
	 * @return array{0:string,1:string,2:string} bytes, mime, engine
	 */
	public function requestSpeech(string $providerUrl, string $model, string $voiceId, float $speed, string $text): array
	{
		$host = strtolower((string)(parse_url($providerUrl, PHP_URL_HOST) ?? ''));
		$url = rtrim($providerUrl, '/') . '/audio/speech';
		$headers = ['Content-Type' => 'application/json', 'Accept' => 'audio/*'];
		$storedKey = $this->settings->getString('tts_api_key', '');
		if ($storedKey !== '') {
			$headers['Authorization'] = 'Bearer ' . $this->cipher->decrypt($storedKey);
		}
		$body = (string)json_encode([
			'model' => $model,
			'input' => $text,
			'voice' => $voiceId,
			'speed' => $speed,
			'response_format' => 'mp3',
		]);
		$response = $this->http->request('POST', $url, [$host], $headers, $body, 25_000_000, str_starts_with($providerUrl, 'http://'));
		if ($response['status'] < 200 || $response['status'] >= 300) {
			throw new \RuntimeException('tts_provider_error');
		}
		$mime = is_string($response['headers']['content-type'] ?? null) ? (string)$response['headers']['content-type'] : 'audio/mpeg';
		if (!str_starts_with($mime, 'audio/') || $response['body'] === '') {
			throw new \RuntimeException('tts_provider_invalid_response');
		}
		return [$response['body'], $mime, 'provider'];
	}

	/** @return array{0:string,1:string,2:string} */
	private function synthesizeFromTaskProcessing(string $userId, string $text): array
	{
		$task = new Task(self::TASK_TYPE, ['input' => $text], 'bookcheck', $userId);
		$result = $this->taskProcessing->runTask($task);
		$output = $result->getOutput();
		$speech = is_array($output) ? ($output['speech'] ?? null) : null;
		if (!is_string($speech) || $speech === '' || !is_file($speech) || !is_readable($speech)) {
			throw new \RuntimeException('tts_output_unreadable');
		}
		$bytes = (string)file_get_contents($speech);
		$mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'audio/mpeg';
		@unlink($speech);
		return [$bytes, $mime, 'taskprocessing'];
	}

	/** @return array{path:string,mime:string,cached:bool,engine:string}|null */
	private function cachedSegment(string $userId, string $cacheKey): ?array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(Schema::TTS_SEGMENTS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('cache_key', $qb->createNamedParameter($cacheKey)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		try {
			$folder = $this->appData->getFolder('tts');
			$file = $folder->getFile($cacheKey . '.audio');
		} catch (FilesNotFoundException) {
			return null;
		}
		$temp = tempnam(sys_get_temp_dir(), 'bkc-tts-');
		if ($temp === false) {
			return null;
		}
		@chmod($temp, 0600);
		$in = $file->fopen('rb');
		$out = fopen($temp, 'wb');
		if ($in === false || $out === false) {
			if (is_resource($in)) {
				fclose($in);
			}
			if (is_resource($out)) {
				fclose($out);
			}
			@unlink($temp);
			return null;
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		$qb = $this->db->getQueryBuilder();
		$qb->update(Schema::TTS_SEGMENTS)
			->set('last_used_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return ['path' => $temp, 'mime' => (string)$row['mime'], 'cached' => true, 'engine' => 'cache'];
	}

	private function storeSegment(string $userId, string $cacheKey, string $bytes, string $mime, ?int $bookId, ?string $fileEtag, string $voice, float $speed): string
	{
		try {
			$folder = $this->appData->getFolder('tts');
		} catch (FilesNotFoundException) {
			$folder = $this->appData->newFolder('tts');
		}
		try {
			$file = $folder->getFile($cacheKey . '.audio');
		} catch (FilesNotFoundException) {
			$file = $folder->newFile($cacheKey . '.audio');
		}
		$file->putContent($bytes);
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(Schema::TTS_SEGMENTS)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'cache_key' => $qb->createNamedParameter($cacheKey),
			'book_id' => $qb->createNamedParameter($bookId, $bookId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'file_etag' => $qb->createNamedParameter($fileEtag),
			'voice' => $qb->createNamedParameter($voice),
			'speed' => $qb->createNamedParameter($speed),
			'mime' => $qb->createNamedParameter($mime),
			'bytes' => $qb->createNamedParameter(strlen($bytes), IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'last_used_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$temp = tempnam(sys_get_temp_dir(), 'bkc-tts-');
		$temp = $temp !== false ? $temp : '';
		if ($temp !== '') {
			@chmod($temp, 0600);
			file_put_contents($temp, $bytes);
		}
		return $temp;
	}

	private function assertQuota(string $userId, int $chars): void
	{
		$cap = (int)$this->settings->getString('tts_monthly_char_cap', '200000');
		$month = gmdate('Y-m');
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('input_tokens'))->from(Schema::AI_USAGE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('month', $qb->createNamedParameter($month)))
			->andWhere($qb->expr()->eq('feature', $qb->createNamedParameter('tts')));
		$result = $qb->executeQuery();
		$used = (int)$result->fetchOne();
		$result->closeCursor();
		if ($cap > 0 && $used + $chars > $cap) {
			throw new ForbiddenException('Your monthly text-to-speech limit is reached.', ['tts' => 'quota']);
		}
	}

	private function recordUsage(string $userId, int $chars): void
	{
		$month = gmdate('Y-m');
		$now = time();
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(Schema::AI_USAGE)
			->set('requests', $qb->createFunction('requests + 1'))
			->set('input_tokens', $qb->createFunction('input_tokens + ' . $chars))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('month', $qb->createNamedParameter($month)))
			->andWhere($qb->expr()->eq('feature', $qb->createNamedParameter('tts')))
			->executeStatement();
		if ($updated === 0) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert(Schema::AI_USAGE)->values([
				'user_id' => $qb->createNamedParameter($userId),
				'month' => $qb->createNamedParameter($month),
				'feature' => $qb->createNamedParameter('tts'),
				'requests' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'input_tokens' => $qb->createNamedParameter($chars, IQueryBuilder::PARAM_INT),
				'output_tokens' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'cost_milli' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		}
	}

	private function boolValue(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
	}
}
