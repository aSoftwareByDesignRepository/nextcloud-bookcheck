<?php

declare(strict_types=1);

/**
 * Tables and app-data paths included in pre-update upgrade backups.
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate via:
 *     php scripts/sync-upgrade-backup.php --app=bookcheck
 */
namespace OCA\BookCheck\Service;

final class UpgradeBackupCatalog
{
	public const APP_ID = 'bookcheck';

	public const FORMAT_VERSION = 1;

	public const APPDATA_ROOT = 'upgrade-backups';

	/** @var list<string> App-data folder names (under appdata_<instance>/bookcheck/) to include in snapshots. */
	public const APPDATA_FOLDERS = [

	];

	public const CONFIG_MAX_SNAPSHOTS = 'upgrade_backup_max_snapshots';

	public const CONFIG_LAST_SNAPSHOT_ID = 'upgrade_backup_last_snapshot_id';

	public const DEFAULT_MAX_SNAPSHOTS = 5;

	public const MAX_SNAPSHOTS_LIMIT = 20;

	/** @var list<string> */
	public const BACKUP_TABLES = [
		'bkc_ai_acks',
		'bkc_ai_jobs',
		'bkc_ai_usage',
		'bkc_annot_tomb',
		'bkc_annotations',
		'bkc_audit',
		'bkc_book_files',
		'bkc_collection_grants',
		'bkc_collection_items',
		'bkc_collections',
		'bkc_conversion_jobs',
		'bkc_daily_stats',
		'bkc_dock_items',
		'bkc_docks',
		'bkc_external_refs',
		'bkc_file_meta',
		'bkc_goals',
		'bkc_guide_shares',
		'bkc_hc_matches',
		'bkc_hc_queue',
		'bkc_hc_state',
		'bkc_idempotency',
		'bkc_import_runs',
		'bkc_kobo_activity',
		'bkc_kobo_devices',
		'bkc_kobo_state',
		'bkc_koreader_devices',
		'bkc_koreader_pending',
		'bkc_koreader_state',
		'bkc_libraries',
		'bkc_mail_group_members',
		'bkc_mail_groups',
		'bkc_mail_prefs',
		'bkc_mail_providers',
		'bkc_mail_recipients',
		'bkc_mail_sends',
		'bkc_mail_templates',
		'bkc_preferences',
		'bkc_progress',
		'bkc_req_events',
		'bkc_req_watchers',
		'bkc_requests',
		'bkc_sessions',
		'bkc_smart_scopes',
		'bkc_story_guides',
		'bkc_tts_segments',
		'bkc_user_books',
	];

	/** @var list<string> */
	public const RESTORE_TABLE_ORDER = [
		'bkc_ai_acks',
		'bkc_ai_jobs',
		'bkc_ai_usage',
		'bkc_annot_tomb',
		'bkc_annotations',
		'bkc_audit',
		'bkc_book_files',
		'bkc_collection_grants',
		'bkc_collection_items',
		'bkc_collections',
		'bkc_conversion_jobs',
		'bkc_daily_stats',
		'bkc_dock_items',
		'bkc_docks',
		'bkc_external_refs',
		'bkc_file_meta',
		'bkc_goals',
		'bkc_guide_shares',
		'bkc_hc_matches',
		'bkc_hc_queue',
		'bkc_hc_state',
		'bkc_idempotency',
		'bkc_import_runs',
		'bkc_kobo_activity',
		'bkc_kobo_devices',
		'bkc_kobo_state',
		'bkc_koreader_devices',
		'bkc_koreader_pending',
		'bkc_koreader_state',
		'bkc_libraries',
		'bkc_mail_group_members',
		'bkc_mail_groups',
		'bkc_mail_prefs',
		'bkc_mail_providers',
		'bkc_mail_recipients',
		'bkc_mail_sends',
		'bkc_mail_templates',
		'bkc_preferences',
		'bkc_progress',
		'bkc_req_events',
		'bkc_req_watchers',
		'bkc_requests',
		'bkc_sessions',
		'bkc_smart_scopes',
		'bkc_story_guides',
		'bkc_tts_segments',
		'bkc_user_books',
	];

	public static function isBackupTable(string $table): bool
	{
		return in_array($table, self::BACKUP_TABLES, true);
	}

	public static function clampMaxSnapshots(int $requested): int
	{
		return max(1, min(self::MAX_SNAPSHOTS_LIMIT, $requested));
	}

	/**
	 * @return list<string>
	 */
	public static function existingBackupTables(callable $tableExists): array
	{
		$existing = [];
		foreach (self::BACKUP_TABLES as $table) {
			if ($tableExists($table)) {
				$existing[] = $table;
			}
		}

		return $existing;
	}

	/**
	 * @param list<string> $presentTables
	 * @return list<string>
	 */
	public static function sortedRestoreTables(array $presentTables): array
	{
		$present = array_fill_keys($presentTables, true);
		$ordered = [];
		foreach (self::RESTORE_TABLE_ORDER as $table) {
			if (isset($present[$table])) {
				$ordered[] = $table;
			}
		}

		foreach ($presentTables as $table) {
			if (!in_array($table, $ordered, true)) {
				$ordered[] = $table;
			}
		}

		return $ordered;
	}
}
