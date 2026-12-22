<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\AppInfo\Application;
use OCP\IConfig;

class SettingsService {
	private const PREFIX = 'bookcheck_';

	public function __construct(private IConfig $config) {
	}

	public function getAccessMode(): string {
		$mode = (string)$this->config->getAppValue(Application::APP_ID, 'access_mode', 'open');
		return in_array($mode, ['open', 'restricted'], true) ? $mode : 'open';
	}

	public function setAccessMode(string $mode): void {
		$this->config->setAppValue(Application::APP_ID, 'access_mode', in_array($mode, ['open', 'restricted'], true) ? $mode : 'open');
	}

	/** @return list<string> */
	public function getAccessAllowedGroupIds(): array { return $this->getJsonList('access_allowed_group_ids'); }
	/** @param list<string> $ids */
	public function setAccessAllowedGroupIds(array $ids): void { $this->setJsonList('access_allowed_group_ids', $ids); }

	/** @return list<string> */
	public function getAccessAllowedUserIds(): array { return $this->getJsonList('access_allowed_user_ids'); }
	/** @param list<string> $ids */
	public function setAccessAllowedUserIds(array $ids): void { $this->setJsonList('access_allowed_user_ids', $ids); }

	/** @return list<string> */
	public function getAppAdminUserIds(): array { return $this->getJsonList('app_admin_user_ids'); }
	/** @param list<string> $ids */
	public function setAppAdminUserIds(array $ids): void { $this->setJsonList('app_admin_user_ids', $ids); }

	/** @return list<string> */
	public function getLibraryManagerUserIds(): array { return $this->getJsonList('library_manager_user_ids'); }
	/** @param list<string> $ids */
	public function setLibraryManagerUserIds(array $ids): void { $this->setJsonList('library_manager_user_ids', $ids); }

	public function getBool(string $key, bool $default = false): bool {
		$raw = $this->config->getAppValue(Application::APP_ID, $key, $default ? '1' : '0');
		return $raw === '1' || $raw === 'true';
	}

	public function setBool(string $key, bool $value): void {
		$this->config->setAppValue(Application::APP_ID, $key, $value ? '1' : '0');
	}

	public function getString(string $key, string $default = ''): string {
		return (string)$this->config->getAppValue(Application::APP_ID, $key, $default);
	}

	public function setString(string $key, string $value): void {
		$this->config->setAppValue(Application::APP_ID, $key, $value);
	}

	/** @return list<string> */
	private function getJsonList(string $key): array {
		$raw = $this->config->getAppValue(Application::APP_ID, $key, '[]');
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) return [];
		$out = [];
		foreach ($decoded as $v) {
			if (is_string($v) && $v !== '') $out[] = $v;
		}
		return array_values(array_unique($out));
	}

	/** @param list<string> $ids */
	private function setJsonList(string $key, array $ids): void {
		$clean = [];
		foreach ($ids as $id) {
			if (is_string($id) && $id !== '' && !in_array($id, $clean, true)) {
				$clean[] = $id;
			}
		}
		$this->config->setAppValue(Application::APP_ID, $key, json_encode(array_values($clean)));
	}
}
