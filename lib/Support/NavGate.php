<?php

declare(strict_types=1);

namespace OCA\BookCheck\Support;

use OCP\AppFramework\IAppContainer;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory as IL10NFactory;
use Psr\Log\LoggerInterface;

/**
 * Per-user app-menu gating (from _shared/nav-gate template shape).
 * Fail-closed: excluded users get a non-link entry (hidden from web + OCS nav).
 */
final class NavGate {
	private function __construct() {
	}

	/**
	 * @param callable(string $uid, IAppContainer $container): bool $hasAccess
	 */
	public static function register(
		IAppContainer $container,
		string $route,
		string $icon,
		string $name,
		int $order,
		callable $hasAccess,
	): void {
		try {
			$nav = $container->get(INavigationManager::class);
		} catch (\Throwable $e) {
			try {
				$container->get(LoggerInterface::class)->error('NavGate: navigation manager unavailable', [
					'app' => 'bookcheck', 'exception' => $e,
				]);
			} catch (\Throwable) {
			}
			return;
		}
		$nav->add(static function () use ($container, $route, $icon, $name, $order, $hasAccess): array {
			$uid = $container->get(IUserSession::class)->getUser()?->getUID();
			$allowed = false;
			if ($uid !== null && $uid !== '') {
				try {
					$allowed = (bool)$hasAccess($uid, $container);
				} catch (\Throwable) {
					$allowed = false;
				}
			}
			if (!$allowed) {
				return ['id' => 'bookcheck', 'type' => 'hidden', 'name' => '', 'order' => PHP_INT_MAX];
			}
			$url = $container->get(IURLGenerator::class);
			try {
				$iconPath = $url->imagePath('bookcheck', $icon);
			} catch (\RuntimeException) {
				$iconPath = $url->imagePath('core', 'default-app-icon');
			}
			return [
				'id' => 'bookcheck',
				'app' => 'bookcheck',
				'type' => 'link',
				'order' => $order,
				'href' => $url->linkToRoute($route),
				'icon' => $iconPath,
				'name' => $container->get(IL10NFactory::class)->get('bookcheck')->t($name),
			];
		});
	}
}
