<?php

declare(strict_types=1);

namespace OCA\BookCheck\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;

final class Schema {
	public const LIBRARIES = 'bkc_libraries';
	public const USER_BOOKS = 'bkc_user_books';
	public const FILE_META = 'bkc_file_meta';
	public const PROGRESS = 'bkc_progress';
	public const SESSIONS = 'bkc_sessions';
	public const ANNOTATIONS = 'bkc_annotations';
	public const ANNOTATION_TOMBSTONES = 'bkc_annot_tomb';
	public const COLLECTIONS = 'bkc_collections';
	public const COLLECTION_ITEMS = 'bkc_collection_items';
	public const COLLECTION_GRANTS = 'bkc_collection_grants';
	public const PREFERENCES = 'bkc_preferences';
	public const AUDIT = 'bkc_audit';
	public const IMPORT_RUNS = 'bkc_import_runs';
	public const GOALS = 'bkc_goals';
	public const DAILY_STATS = 'bkc_daily_stats';
	public const CONVERSION_JOBS = 'bkc_conversion_jobs';
	public const SMART_SCOPES = 'bkc_smart_scopes';
	public const EXTERNAL_REFS = 'bkc_external_refs';
	public const BOOK_FILES = 'bkc_book_files';
	public const REQUESTS = 'bkc_requests';
	public const REQ_WATCHERS = 'bkc_req_watchers';
	public const REQ_EVENTS = 'bkc_req_events';

	public static function create(ISchemaWrapper $schema): void {
		if (!$schema->hasTable(self::LIBRARIES)) {
			$t = $schema->createTable(self::LIBRARIES);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('root_file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id'], 'bkc_lib_user');
			$t->addUniqueIndex(['user_id', 'root_file_id'], 'bkc_lib_user_root');
		}

		if (!$schema->hasTable(self::FILE_META)) {
			$t = $schema->createTable(self::FILE_META);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('etag', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => '']);
			$t->addColumn('mime', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
			$t->addColumn('format', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('size', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 512, 'default' => '']);
			$t->addColumn('authors_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('language', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('publisher', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('published_at', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('identifiers_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('cover_file_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('page_count', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('series', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('series_index', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('extract_version', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('scan_status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'pending']);
			$t->addColumn('scan_error', Types::TEXT, ['notnull' => false]);
			$t->addColumn('scanned_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['file_id', 'etag'], 'bkc_fmeta_file_etag');
			$t->addIndex(['file_id'], 'bkc_fmeta_file');
		}

		if (!$schema->hasTable(self::USER_BOOKS)) {
			$t = $schema->createTable(self::USER_BOOKS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('library_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_meta_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 512, 'default' => '']);
			$t->addColumn('authors_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('format', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'unread']);
			$t->addColumn('hidden', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'file_id'], 'bkc_ub_user_file');
			$t->addIndex(['user_id', 'library_id'], 'bkc_ub_user_lib');
			$t->addIndex(['user_id', 'updated_at'], 'bkc_ub_user_updated');
		}

		if (!$schema->hasTable(self::PROGRESS)) {
			$t = $schema->createTable(self::PROGRESS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('format', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('locator_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('furthest_locator_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('percent', Types::DECIMAL, ['notnull' => false, 'precision' => 5, 'scale' => 2]);
			$t->addColumn('furthest_percent', Types::DECIMAL, ['notnull' => false, 'precision' => 5, 'scale' => 2]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'unread']);
			$t->addColumn('client', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('started_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('finished_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('version', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 1]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'book_id'], 'bkc_prog_user_book');
			$t->addIndex(['user_id', 'updated_at'], 'bkc_prog_user_updated');
		}

		if (!$schema->hasTable(self::SESSIONS)) {
			$t = $schema->createTable(self::SESSIONS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('client', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('started_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('ended_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('seconds', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'book_id'], 'bkc_sess_user_book');
			$t->addIndex(['user_id', 'started_at'], 'bkc_sess_user_started');
		}

		if (!$schema->hasTable(self::ANNOTATIONS)) {
			$t = $schema->createTable(self::ANNOTATIONS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('uuid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'highlight']);
			$t->addColumn('color', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('locator_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('quote', Types::TEXT, ['notnull' => false]);
			$t->addColumn('note', Types::TEXT, ['notnull' => false]);
			$t->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'web']);
			$t->addColumn('source_fingerprint', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('approximate', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('deleted_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'book_id'], 'bkc_ann_user_book');
			$t->addIndex(['user_id', 'updated_at'], 'bkc_ann_user_updated');
			$t->addUniqueIndex(['user_id', 'source_fingerprint'], 'bkc_ann_user_fp_uq');
		}

		if (!$schema->hasTable(self::IMPORT_RUNS)) {
			$t = $schema->createTable(self::IMPORT_RUNS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'pending']);
			$t->addColumn('counts_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('reasons_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('finished_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'kind', 'created_at'], 'bkc_import_user_kind');
		}

		if (!$schema->hasTable(self::GOALS)) {
			$t = $schema->createTable(self::GOALS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('daily_minutes', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('daily_pages', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('annual_books', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id'], 'bkc_goals_user');
		}

		if (!$schema->hasTable(self::DAILY_STATS)) {
			$t = $schema->createTable(self::DAILY_STATS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('seconds', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('pages', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'day'], 'bkc_daily_user_day');
		}

		if (!$schema->hasTable(self::CONVERSION_JOBS)) {
			$t = $schema->createTable(self::CONVERSION_JOBS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source_file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source_etag', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('source_format', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
			$t->addColumn('target_format', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
			$t->addColumn('preset', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'fixed-v1']);
			$t->addColumn('engine', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('engine_version', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('cache_key', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('output_filename', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('output_size', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('output_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'queued']);
			$t->addColumn('error_code', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('destination_file_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('client_request_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('worker_pid', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('started_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('finished_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'status'], 'bkc_conv_user_status');
			$t->addIndex(['user_id', 'cache_key'], 'bkc_conv_user_cache');
			$t->addIndex(['user_id', 'client_request_id'], 'bkc_conv_user_request');
			$t->addIndex(['book_id'], 'bkc_conv_book');
		}

		if (!$schema->hasTable(self::ANNOTATION_TOMBSTONES)) {
			$t = $schema->createTable(self::ANNOTATION_TOMBSTONES);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('annotation_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('deleted_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('source', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'annotation_id'], 'bkc_annotomb_uniq');
			$t->addIndex(['user_id', 'book_id'], 'bkc_annotomb_user_book');
		}

		if (!$schema->hasTable(self::COLLECTIONS)) {
			$t = $schema->createTable(self::COLLECTIONS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('owner_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('is_public', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('visibility', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'private']);
			$t->addColumn('cover_choice', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['owner_user_id'], 'bkc_col_owner');
		}

		if (!$schema->hasTable(self::COLLECTION_ITEMS)) {
			$t = $schema->createTable(self::COLLECTION_ITEMS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('collection_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('fingerprint', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('added_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('added_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['collection_id', 'book_id'], 'bkc_colitem_uniq');
			$t->addIndex(['collection_id', 'position'], 'bkc_colitem_pos');
		}

		if (!$schema->hasTable(self::COLLECTION_GRANTS)) {
			$t = $schema->createTable(self::COLLECTION_GRANTS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('collection_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('principal_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('principal_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('granted_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['collection_id', 'principal_type', 'principal_id'], 'bkc_colgrant_uq');
			$t->addIndex(['principal_type', 'principal_id'], 'bkc_colgrant_principal');
		}

		if (!$schema->hasTable(self::PREFERENCES)) {
			$t = $schema->createTable(self::PREFERENCES);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('key', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('value_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'key'], 'bkc_pref_user_key');
		}

		if (!$schema->hasTable(self::AUDIT)) {
			$t = $schema->createTable(self::AUDIT);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('actor_user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('target_type', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('target_id', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('detail_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['created_at'], 'bkc_audit_created');
			$t->addIndex(['actor_user_id', 'created_at'], 'bkc_audit_actor');
		}

		if (!$schema->hasTable(self::REQUESTS)) {
			$t = $schema->createTable(self::REQUESTS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('author', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('isbn', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('medium', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'ebook']);
			$t->addColumn('language', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'en']);
			$t->addColumn('note', Types::TEXT, ['notnull' => false]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 24, 'default' => 'pending']);
			$t->addColumn('destination_library_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('moderator_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('moderator_note', Types::TEXT, ['notnull' => false]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('settled_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'state'], 'bkc_req_user_state');
			$t->addIndex(['state'], 'bkc_req_state');
		}

		if (!$schema->hasTable(self::REQ_WATCHERS)) {
			$t = $schema->createTable(self::REQ_WATCHERS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('request_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['request_id', 'user_id'], 'bkc_reqw_uq');
			$t->addIndex(['user_id'], 'bkc_reqw_user');
		}

		if (!$schema->hasTable(self::REQ_EVENTS)) {
			$t = $schema->createTable(self::REQ_EVENTS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('request_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('actor_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('event', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('detail_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['request_id', 'created_at'], 'bkc_reqe_req');
		}

		if (!$schema->hasTable(self::BOOK_FILES)) {
			$t = $schema->createTable(self::BOOK_FILES);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('book_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('format', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
			$t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 24, 'default' => 'primary']);
			$t->addColumn('is_primary', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('fingerprint', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('added_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['user_id', 'book_id', 'file_id'], 'bkc_bf_user_book_file');
			$t->addIndex(['user_id', 'file_id'], 'bkc_bf_user_file');
		}

		if (!$schema->hasTable(self::EXTERNAL_REFS)) {
			$t = $schema->createTable(self::EXTERNAL_REFS);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('scope_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('scope_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source_app', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('source_ref', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('display_label', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('url_snapshot', Types::STRING, ['notnull' => false, 'length' => 2048]);
			$t->addColumn('linked_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('linked_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id', 'scope_type', 'scope_id'], 'bkc_extref_scope');
		}

		if (!$schema->hasTable(self::SMART_SCOPES)) {
			$t = $schema->createTable(self::SMART_SCOPES);
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('rules_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['user_id'], 'bkc_scope_user');
		}


	}

	/**
	 * Additive column repair for instances whose tables predate a column.
	 * Never drops or renames anything.
	 */
	public static function ensureColumns(ISchemaWrapper $schema): void {
		if ($schema->hasTable(self::PROGRESS)) {
			$t = $schema->getTable(self::PROGRESS);
			$columns = [
				'furthest_locator_json' => [Types::TEXT, ['notnull' => false]],
				'furthest_percent' => [Types::DECIMAL, ['notnull' => false, 'precision' => 5, 'scale' => 2]],
				'started_at' => [Types::BIGINT, ['notnull' => false, 'unsigned' => true]],
				'finished_at' => [Types::BIGINT, ['notnull' => false, 'unsigned' => true]],
			];
			foreach ($columns as $name => [$type, $options]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, $options);
				}
			}
		}

		if ($schema->hasTable(self::COLLECTIONS)) {
			$t = $schema->getTable(self::COLLECTIONS);
			$columns = [
				'description' => [Types::TEXT, ['notnull' => false]],
				'visibility' => [Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'private']],
				'cover_choice' => [Types::STRING, ['notnull' => false, 'length' => 64]],
			];
			foreach ($columns as $name => [$type, $options]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, $options);
				}
			}
		}

		if ($schema->hasTable(self::COLLECTION_ITEMS)) {
			$t = $schema->getTable(self::COLLECTION_ITEMS);
			$columns = [
				'file_id' => [Types::BIGINT, ['notnull' => false, 'unsigned' => true]],
				'fingerprint' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'added_by' => [Types::STRING, ['notnull' => false, 'length' => 64]],
			];
			foreach ($columns as $name => [$type, $options]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, $options);
				}
			}
			if (!$t->hasIndex('bkc_colitem_file')) {
				$t->addIndex(['collection_id', 'file_id'], 'bkc_colitem_file');
			}
		}

		if ($schema->hasTable(self::ANNOTATIONS)) {
			$t = $schema->getTable(self::ANNOTATIONS);
			$columns = [
				'uuid' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'source_fingerprint' => [Types::STRING, ['notnull' => false, 'length' => 64]],
				'approximate' => [Types::SMALLINT, ['notnull' => true, 'default' => 0]],
			];
			foreach ($columns as $name => [$type, $options]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, $options);
				}
			}
			if (!$t->hasIndex('bkc_ann_user_fp_uq')) {
				$t->addUniqueIndex(['user_id', 'source_fingerprint'], 'bkc_ann_user_fp_uq');
			}
		}

		if ($schema->hasTable(self::FILE_META)) {
			$t = $schema->getTable(self::FILE_META);
			$columns = [
				'page_count' => [Types::INTEGER, ['notnull' => false]],
				'series' => [Types::STRING, ['notnull' => false, 'length' => 255]],
				'series_index' => [Types::STRING, ['notnull' => false, 'length' => 32]],
				'extract_version' => [Types::INTEGER, ['notnull' => true, 'default' => 0]],
			];
			foreach ($columns as $name => [$type, $options]) {
				if (!$t->hasColumn($name)) {
					$t->addColumn($name, $type, $options);
				}
			}
		}

	}

	/** @return list<string> */
	public static function tableNames(): array {
		return [
			self::LIBRARIES, self::USER_BOOKS, self::FILE_META, self::PROGRESS, self::SESSIONS,
			self::ANNOTATIONS, self::ANNOTATION_TOMBSTONES, self::COLLECTIONS, self::COLLECTION_ITEMS, self::COLLECTION_GRANTS,
			self::PREFERENCES, self::AUDIT, self::IMPORT_RUNS, self::GOALS, self::DAILY_STATS, self::CONVERSION_JOBS, self::SMART_SCOPES, self::EXTERNAL_REFS, self::BOOK_FILES, self::REQUESTS, self::REQ_WATCHERS, self::REQ_EVENTS,
		];
	}
}
