<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Integration\SiblingFacadeContracts;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

class FacadeProbeService
{
	/** @var array<string, bool> */
	private array $warned = [];

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly ?IURLGenerator $urlGenerator = null,
	) {
	}

	private function warnOnce(string $key, string $message, \Throwable $e): void
	{
		if (isset($this->warned[$key])) {
			return;
		}
		$this->warned[$key] = true;
		$this->logger->warning($message, ['exception' => $e]);
	}

	private function probeApp(string $appId, string $facadeClass, int $minVersion): array
	{
		try {
			$enabled = $this->appManager->isEnabledForUser($appId);
		} catch (\Throwable $e) {
			$this->warnOnce('probe_' . $appId, 'BookCheck sibling probe failed for ' . $appId, $e);
			return ['available' => false, 'usable' => false, 'reason' => 'probe_failed'];
		}
		if (!$enabled) {
			return ['available' => false, 'usable' => false, 'reason' => 'disabled'];
		}
		if (!class_exists($facadeClass)) {
			return ['available' => true, 'usable' => false, 'reason' => 'facade_missing'];
		}
		$version = defined($facadeClass . '::FACADE_VERSION') ? (int)constant($facadeClass . '::FACADE_VERSION') : 0;
		if ($version < $minVersion) {
			return ['available' => true, 'usable' => false, 'reason' => 'too_old'];
		}
		return ['available' => true, 'usable' => true, 'reason' => null];
	}

	public function learncheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::LEARNCHECK_APP,
			SiblingFacadeContracts::LEARNCHECK_COMPLETION_FACADE,
			SiblingFacadeContracts::LEARNCHECK_COMPLETION_MIN_VERSION,
		)['usable'];
	}

	public function audiocheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::AUDIOCHECK_APP,
			SiblingFacadeContracts::AUDIOCHECK_READ_FACADE,
			SiblingFacadeContracts::AUDIOCHECK_READ_MIN_VERSION,
		)['usable'];
	}

	public function vaultcheckAvailable(): bool
	{
		return $this->probeApp(
			SiblingFacadeContracts::VAULTCHECK_APP,
			SiblingFacadeContracts::VAULTCHECK_SECRET_FACADE,
			SiblingFacadeContracts::VAULTCHECK_SECRET_MIN_VERSION,
		)['usable'];
	}

	public function optionalSiblingAvailable(string $appId): bool
	{
		$facadeClass = SiblingFacadeContracts::OPTIONAL_SIBLINGS[$appId] ?? null;
		if ($facadeClass === null) {
			return false;
		}
		return $this->probeApp($appId, $facadeClass, 1)['usable'];
	}

	public function capabilityMatrix(): array
	{
		$lc = $this->probeApp(
			SiblingFacadeContracts::LEARNCHECK_APP,
			SiblingFacadeContracts::LEARNCHECK_COMPLETION_FACADE,
			SiblingFacadeContracts::LEARNCHECK_COMPLETION_MIN_VERSION,
		);
		$ac = $this->probeApp(
			SiblingFacadeContracts::AUDIOCHECK_APP,
			SiblingFacadeContracts::AUDIOCHECK_READ_FACADE,
			SiblingFacadeContracts::AUDIOCHECK_READ_MIN_VERSION,
		);
		$vc = $this->probeApp(
			SiblingFacadeContracts::VAULTCHECK_APP,
			SiblingFacadeContracts::VAULTCHECK_SECRET_FACADE,
			SiblingFacadeContracts::VAULTCHECK_SECRET_MIN_VERSION,
		);
		return [
			'learncheck' => $lc['usable'],
			'audiocheck' => $ac['usable'],
			'vaultcheck' => $vc['usable'],
			'learncheck_detail' => $lc,
			'audiocheck_detail' => $ac,
			'vaultcheck_detail' => $vc,
		];
	}

	/**
	 * @return array{chips:list<mixed>,offline:list<mixed>,unavailable:list<mixed>}
	 */
	public function attentionFromSiblings(string $actorUid): array
	{
		$actorUid = trim($actorUid);
		if ($actorUid === '') {
			return ['chips' => [], 'offline' => [], 'unavailable' => []];
		}
		$probes = [
			'arbeitszeitcheck' => ['facade' => 'OCA\\ArbeitszeitCheck\\Public\\AzcAttentionReadFacade', 'label' => 'ArbeitszeitCheck'],
			'learncheck' => ['facade' => 'OCA\\LearnCheck\\Public\\LrcAttentionReadFacade', 'label' => 'LearnCheck'],
			'audiocheck' => ['facade' => 'OCA\\AudioCheck\\Public\\AcAttentionReadFacade', 'label' => 'AudioCheck'],
			'privacycheck' => ['facade' => 'OCA\\PrivacyCheck\\Public\\PrcAttentionReadFacade', 'label' => 'PrivacyCheck'],
			'ticketcheck' => ['facade' => 'OCA\\Ticketcheck\\Public\\TcAttentionReadFacade', 'label' => 'TicketCheck'],
		];
		$chips = [];
		$offline = [];
		$unavailable = [];
		foreach ($probes as $appId => $meta) {
			$facadeClass = (string)$meta['facade'];
			$label = (string)$meta['label'];
			try {
				$enabled = $this->appManager->isEnabledForUser($appId);
			} catch (\Throwable $e) {
				$this->warnOnce('attention_' . $appId, 'BookCheck attention probe failed for ' . $appId, $e);
				$unavailable[] = $label;
				continue;
			}
			$exists = class_exists($facadeClass);
			$version = $exists && defined($facadeClass . '::FACADE_VERSION') ? (int)constant($facadeClass . '::FACADE_VERSION') : 0;
			if (!$enabled || !$exists || $version < 1) {
				if ($enabled && (!$exists || $version < 1)) {
					$unavailable[] = $label;
				}
				continue;
			}
			try {
				$facade = \OCP\Server::get($facadeClass);
				if (!is_object($facade)) {
					throw new \RuntimeException('facade not object');
				}
				$items = method_exists($facade, 'itemsForActor') ? $facade->itemsForActor($actorUid) : [];
			} catch (\Throwable $e) {
				$this->warnOnce('attention_' . $appId, 'BookCheck attention probe failed for ' . $appId, $e);
				$unavailable[] = $label;
				continue;
			}
			if (!is_array($items) || $items === []) {
				continue;
			}
			$total = 0;
			foreach ($items as $item) {
				if (is_array($item)) {
					$total += max(0, (int)($item['count'] ?? 0));
				}
			}
			if ($total > 0) {
				$chips[] = ['appId' => $appId, 'label' => $label, 'total' => $total, 'items' => $items];
			}
		}
		return ['chips' => $chips, 'offline' => $offline, 'unavailable' => $unavailable];
	}
}
