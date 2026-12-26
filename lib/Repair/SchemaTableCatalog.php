<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Tables that must exist after bookcheck's current migrations ran —
 * every table ever created minus those intentionally dropped by later
 * migrations. Schema-repair (Ensure*Schema) and schema-readiness probes
 * use EXPECTED_TABLES; uninstall drop lists use UninstallDropTables::TABLES
 * (which deliberately keeps dropped legacy tables for complete cleanup).
 *
 * Regenerate via:
 *     php scripts/check-nextcloud-db-standards.php sync-uninstall --app=bookcheck
 */
namespace OCA\BookCheck\Repair;

final class SchemaTableCatalog
{
	/** @var list<string> */
	public const EXPECTED_TABLES = [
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

	/** @var list<string> tables dropped intentionally by later migrations */
	public const DROPPED_LEGACY_TABLES = [

	];
}
