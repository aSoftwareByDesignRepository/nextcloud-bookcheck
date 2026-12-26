<?php

declare(strict_types=1);

namespace OCA\BookCheck\AppInfo;

use OCP\Lock\ILockingProvider;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCA\BookCheck\Service\UpgradeBackupService;
use OCA\BookCheck\Repair\BackupBeforeUpdate;
use OCA\BookCheck\Collaboration\Reference\BookReferenceProvider;
use OCA\BookCheck\Capabilities;
use OCA\BookCheck\Dashboard\BookContinueWidget;
use OCA\BookCheck\Flow\FlowEntityRegistrationListener;
use OCA\BookCheck\Flow\FlowEvents;
use OCA\BookCheck\Search\BookSearchProvider;
use OCA\BookCheck\Notification\BookNotifier;
use OCA\BookCheck\Middleware\AccessDoorMiddleware;
use OCA\BookCheck\Middleware\ThrottleMiddleware;
use OCA\BookCheck\Listener\UserDeletedListener;
use OCA\BookCheck\Repair\EnsureSchema;
use OCA\BookCheck\Repair\UninstallDropTables;
use OCA\BookCheck\Service\AccessControlService;
use OCA\BookCheck\Support\NavGate;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserDeletedEvent;
use OCP\WorkflowEngine\Events\RegisterEntitiesEvent;
use OCA\BookCheck\Repair\VerifyDeployedTree;

class Application extends App implements IBootstrap {
	public const APP_ID = 'bookcheck';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		$context->registerMiddleware(AccessDoorMiddleware::class);
		$context->registerMiddleware(ThrottleMiddleware::class);
		// No license middleware exists: the companion is a one-time store
		// purchase and the server has no license or seat gate (D-BKC-025).
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);

		// FM-19 platform integrations (each capability-probed by Nextcloud).
		$context->registerSearchProvider(BookSearchProvider::class);
		$context->registerDashboardWidget(BookContinueWidget::class);
		$context->registerReferenceProvider(BookReferenceProvider::class);
		$context->registerCapability(Capabilities::class);
		$context->registerNotifierService(BookNotifier::class);
		$context->registerEventListener(RegisterEntitiesEvent::class, FlowEntityRegistrationListener::class);

		// Repair-step DI (explicit registration for occ upgrade safety).
		$context->registerService(EnsureSchema::class, function ($c): EnsureSchema {
			return new EnsureSchema($c->get(\OCP\IDBConnection::class));
		});

		$context->registerService(\OCA\BookCheck\Public\BkcBookPickerFacade::class, function ($c): \OCA\BookCheck\Public\BkcBookPickerFacade {
			return new \OCA\BookCheck\Public\BkcBookPickerFacade(
				$c->get(\OCA\BookCheck\Service\BookService::class),
				$c->get(\OCP\IConfig::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BookCheck\Public\BkcReadingProgressReadFacade::class, function ($c): \OCA\BookCheck\Public\BkcReadingProgressReadFacade {
			return new \OCA\BookCheck\Public\BkcReadingProgressReadFacade(
				$c->get(\OCA\BookCheck\Service\BookService::class),
				$c->get(\OCA\BookCheck\Service\ProgressService::class),
				$c->get(\OCA\BookCheck\Util\ReadingProofMapper::class),
				$c->get(\OCP\IConfig::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BookCheck\Public\BkcProgressFacade::class, function ($c): \OCA\BookCheck\Public\BkcProgressFacade {
			return new \OCA\BookCheck\Public\BkcProgressFacade(
				$c->get(\OCA\BookCheck\Service\BookService::class),
				$c->get(\OCA\BookCheck\Service\ProgressService::class),
				$c->get(\OCA\BookCheck\Util\ReadingProofMapper::class),
				$c->get(\OCP\IConfig::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BookCheck\Public\CheckAttention::class, function ($c): \OCA\BookCheck\Public\CheckAttention {
			return new \OCA\BookCheck\Public\CheckAttention(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCA\BookCheck\Service\AccessControlService::class),
				$c->get(\OCA\BookCheck\Util\AttentionAggregator::class),
			);
		});

		$context->registerService(\OCA\BookCheck\Service\FacadeProbeService::class, function ($c): \OCA\BookCheck\Service\FacadeProbeService {
			return new \OCA\BookCheck\Service\FacadeProbeService(
				$c->get(\OCP\App\IAppManager::class),
				$c->get(\Psr\Log\LoggerInterface::class),
				$c->get(\OCP\IURLGenerator::class),
			);
		});
		$context->registerService(\OCA\BookCheck\Service\AudioCheckBridgeService::class, function ($c): \OCA\BookCheck\Service\AudioCheckBridgeService {
			return new \OCA\BookCheck\Service\AudioCheckBridgeService(
				$c->get(\OCA\BookCheck\Service\FacadeProbeService::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BookCheck\Service\VaultSecretRefService::class, function ($c): \OCA\BookCheck\Service\VaultSecretRefService {
			return new \OCA\BookCheck\Service\VaultSecretRefService(
				$c->get(\OCA\BookCheck\Service\FacadeProbeService::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\IConfig::class),
				$c->get(IRootFolder::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->get(\OCP\IDBConnection::class),
				$c->get(\OCP\IConfig::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->get(UpgradeBackupService::class),
			);
		});

	}

	public function boot(IBootContext $context): void {
		$app = $context->getAppContainer();
		// Access door on nav entry (FM-01): hidden for users excluded by the door.
		NavGate::register(
			$app,
			'bookcheck.page.index',
			'app.svg',
			'BookCheck',
			12,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->canUseApp($uid),
		);
	}
}
