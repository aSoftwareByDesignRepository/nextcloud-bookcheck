<?php

declare(strict_types=1);

namespace OCA\BookCheck\Repair;

/**
 * FM-25 / AC-25-1/2 / INV-7: distinguishes a real app removal from a mere
 * disable (including auto-disable during a server upgrade).
 *
 * Nextcloud executes `<uninstall>` repair steps for both
 * `AppManager::disableApp()` and `Installer::removeApp()`, so destructive
 * cleanup must prove it is in a removal context before dropping anything.
 */
final class UninstallRepairFlow
{
	/**
	 * @param list<array{class?: string, function?: string, type?: string}>|null $backtrace
	 */
	public static function isRemovalContext(?array $backtrace = null): bool
	{
		$frames = $backtrace ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24);

		foreach ($frames as $frame) {
			$class = $frame['class'] ?? '';
			$function = $frame['function'] ?? '';

			if ($class === 'OC\\Installer' && $function === 'removeApp') {
				return true;
			}
			if ($class === 'OC\\Core\\Command\\App\\Remove' && $function === 'execute') {
				return true;
			}
			if ($class === 'OCA\\Settings\\Controller\\AppSettingsController' && $function === 'uninstallApp') {
				return true;
			}
		}

		return false;
	}
}
