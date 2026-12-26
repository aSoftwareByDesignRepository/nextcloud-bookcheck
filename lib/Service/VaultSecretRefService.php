<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Integration\SiblingFacadeContracts;
use Psr\Log\LoggerInterface;

/**
 * FM-28 / AC-28-7: VaultCheck secret reference — write-only by design.
 *
 * BookCheck never reads, logs or copies a secret value. It stores only an
 * opaque reference id and probes VaultCheck capability before use. Any
 * facade error fails closed.
 */
class VaultSecretRefService
{
	public function __construct(
		private FacadeProbeService $probe,
		private LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool
	{
		return $this->probe->vaultcheckAvailable();
	}

	/**
	 * @return array{refId:string,stored:bool}|null
	 */
	public function saveRef(string $userId, int $bookId, string $refId): ?array
	{
		if ($userId === '' || $bookId < 1 || trim($refId) === '' || !$this->isAvailable()) {
			return null;
		}
		$facadeClass = SiblingFacadeContracts::VAULTCHECK_SECRET_FACADE;
		try {
			if (!class_exists($facadeClass)) {
				return null;
			}
			$facade = \OCP\Server::get($facadeClass);
			if (!is_object($facade) || !method_exists($facade, 'storeReference')) {
				// Capability present but no write method: fail closed, no value stored.
				$this->logger->warning('VaultCheck secret facade lacks storeReference');
				return null;
			}
			$result = $facade->storeReference($userId, $bookId, trim($refId));
			if (!is_array($result)) {
				return null;
			}
			return ['refId' => trim($refId), 'stored' => true];
		} catch (\Throwable $e) {
			$this->logger->warning('VaultCheck secret ref save failed', ['errorClass' => $e::class]);
			return null;
		}
	}
}
