<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Integration\SiblingFacadeContracts;
use Psr\Log\LoggerInterface;

class AudioCheckBridgeService
{
	public function __construct(
		private FacadeProbeService $probe,
		private LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool
	{
		return $this->probe->audiocheckAvailable();
	}

	/**
	 * @return array{durationSeconds:int,positionSeconds:int,lastPlayedAt:?string}|null
	 */
	public function audiobookProgress(string $userId, string $bookRef): ?array
	{
		if ($userId === '' || $bookRef === '' || !$this->isAvailable()) {
			return null;
		}
		$facadeClass = SiblingFacadeContracts::AUDIOCHECK_READ_FACADE;
		try {
			if (!class_exists($facadeClass)) {
				return null;
			}
			$facade = \OCP\Server::get($facadeClass);
			if (!is_object($facade) || !method_exists($facade, 'audiobookProgress')) {
				return null;
			}
			$result = $facade->audiobookProgress($userId, $bookRef);
			if (!is_array($result)) {
				return null;
			}
			return [
				'durationSeconds' => max(0, (int)($result['durationSeconds'] ?? $result['durationSeconds'] ?? 0)),
				'positionSeconds' => max(0, (int)($result['positionSeconds'] ?? 0)),
				'lastPlayedAt' => isset($result['lastPlayedAt']) && is_string($result['lastPlayedAt']) ? $result['lastPlayedAt'] : null,
			];
		} catch (\Throwable $e) {
			$this->logger->warning('BookCheck AudioCheck bridge failed', ['errorClass' => $e::class]);
			return null;
		}
	}

	public static function durationMismatch(float $bookDurationSeconds, float $audioDurationSeconds): bool
	{
		if ($bookDurationSeconds <= 0 || $audioDurationSeconds <= 0) {
			return false;
		}
		$diff = abs($bookDurationSeconds - $audioDurationSeconds) / max($bookDurationSeconds, $audioDurationSeconds);
		return $diff > 0.05;
	}

	/**
	 * @param array<string,mixed>|null $audioProgress
	 */
	public static function listeningPercent(?array $audioProgress): ?float
	{
		if (!is_array($audioProgress)) {
			return null;
		}
		$duration = (int)($audioProgress['durationSeconds'] ?? 0);
		$position = (int)($audioProgress['positionSeconds'] ?? 0);
		if ($duration <= 0) {
			return null;
		}
		return round(min(100.0, max(0.0, ($position / $duration) * 100)), 2);
	}
}
