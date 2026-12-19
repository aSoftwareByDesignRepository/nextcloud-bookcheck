<?php

declare(strict_types=1);

return [
	'routes' => [
		// Pages (server-rendered shell)
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#library', 'url' => '/library', 'verb' => 'GET'],
		['name' => 'page#book', 'url' => '/book/{bookId}', 'verb' => 'GET'],
		['name' => 'page#reader', 'url' => '/read/{bookId}', 'verb' => 'GET'],
		['name' => 'page#collections', 'url' => '/collections', 'verb' => 'GET'],
		['name' => 'page#collection', 'url' => '/collections/{collectionId}', 'verb' => 'GET'],
		['name' => 'page#scopes', 'url' => '/scopes', 'verb' => 'GET'],
		['name' => 'page#requests', 'url' => '/requests', 'verb' => 'GET'],
		['name' => 'page#getTheApp', 'url' => '/get-the-app', 'verb' => 'GET'],
		['name' => 'page#highlights', 'url' => '/highlights', 'verb' => 'GET'],
		['name' => 'page#statistics', 'url' => '/statistics', 'verb' => 'GET'],
		['name' => 'page#settings', 'url' => '/settings/{section}', 'verb' => 'GET'],

		// API v1 (web + companion contract base)
		['name' => 'api#bootstrap', 'url' => '/api/v1/bootstrap', 'verb' => 'GET'],
		['name' => 'api#listLibraries', 'url' => '/api/v1/libraries', 'verb' => 'GET'],
		['name' => 'api#createLibrary', 'url' => '/api/v1/libraries', 'verb' => 'POST'],
		['name' => 'api#deleteLibrary', 'url' => '/api/v1/libraries/{libraryId}', 'verb' => 'DELETE'],
		['name' => 'api#scanLibrary', 'url' => '/api/v1/libraries/{libraryId}/scan', 'verb' => 'POST'],
		['name' => 'api#listBooks', 'url' => '/api/v1/books', 'verb' => 'GET'],
		['name' => 'upload#create', 'url' => '/api/v1/books/upload', 'verb' => 'POST'],
		['name' => 'api#listWorks', 'url' => '/api/v1/works', 'verb' => 'GET'],
		['name' => 'api#duplicates', 'url' => '/api/v1/books/duplicates', 'verb' => 'GET'],
		['name' => 'api#getBook', 'url' => '/api/v1/books/{bookId}', 'verb' => 'GET'],
		// Book management (owner-scoped; never touches Nextcloud Files).
		['name' => 'bookActions#update', 'url' => '/api/v1/books/{bookId}', 'verb' => 'PUT'],
		['name' => 'bookActions#destroy', 'url' => '/api/v1/books/{bookId}', 'verb' => 'DELETE'],
		['name' => 'bookActions#bulk', 'url' => '/api/v1/books/bulk', 'verb' => 'POST'],
		['name' => 'bookActions#previewMerge', 'url' => '/api/v1/books/{bookId}/merge/preview', 'verb' => 'GET'],
		['name' => 'bookActions#merge', 'url' => '/api/v1/books/{bookId}/merge', 'verb' => 'POST'],
		['name' => 'api#stream', 'url' => '/api/v1/books/{bookId}/stream', 'verb' => 'GET'],
		['name' => 'api#cover', 'url' => '/api/v1/books/{bookId}/cover', 'verb' => 'GET'],
		['name' => 'api#setCover', 'url' => '/api/v1/books/{bookId}/cover', 'verb' => 'POST'],
		['name' => 'api#deleteCover', 'url' => '/api/v1/books/{bookId}/cover', 'verb' => 'DELETE'],
		['name' => 'api#getProgress', 'url' => '/api/v1/books/{bookId}/progress', 'verb' => 'GET'],
		['name' => 'api#saveProgress', 'url' => '/api/v1/books/{bookId}/progress', 'verb' => 'PUT'],
		['name' => 'api#listAnnotations', 'url' => '/api/v1/books/{bookId}/annotations', 'verb' => 'GET'],
		['name' => 'api#listAllAnnotations', 'url' => '/api/v1/annotations', 'verb' => 'GET'],
		['name' => 'api#createAnnotation', 'url' => '/api/v1/books/{bookId}/annotations', 'verb' => 'POST'],
		['name' => 'api#deleteAnnotation', 'url' => '/api/v1/annotations/{annotationId}', 'verb' => 'DELETE'],
		['name' => 'api#exportAnnotations', 'url' => '/api/v1/books/{bookId}/annotations/export', 'verb' => 'GET'],
		['name' => 'api#search', 'url' => '/api/v1/search', 'verb' => 'GET'],
		['name' => 'api#facets', 'url' => '/api/v1/library/facets', 'verb' => 'GET'],
		['name' => 'api#getReaderPrefs', 'url' => '/api/v1/preferences/reader', 'verb' => 'GET'],
		['name' => 'api#saveReaderPrefs', 'url' => '/api/v1/preferences/reader', 'verb' => 'PUT'],

		// Admin/settings
		['name' => 'api#getAccessDoor', 'url' => '/api/v1/admin/access', 'verb' => 'GET'],
		['name' => 'api#saveAccessDoor', 'url' => '/api/v1/admin/access', 'verb' => 'PUT'],
		['name' => 'api#searchDirectoryUsers', 'url' => '/api/v1/admin/users', 'verb' => 'GET'],
		['name' => 'api#searchDirectoryGroups', 'url' => '/api/v1/admin/groups', 'verb' => 'GET'],
		['name' => 'api#getSettings', 'url' => '/api/v1/settings/{section}', 'verb' => 'GET'],
		['name' => 'api#saveSettings', 'url' => '/api/v1/settings/{section}', 'verb' => 'PUT'],

		// Collections (FM-09/FM-27) — per-viewer filtered, role-aware.
		['name' => 'collection#index', 'url' => '/api/v1/collections', 'verb' => 'GET'],
		['name' => 'collection#create', 'url' => '/api/v1/collections', 'verb' => 'POST'],
		['name' => 'collection#principals', 'url' => '/api/v1/collections/principals', 'verb' => 'GET'],
		['name' => 'collection#show', 'url' => '/api/v1/collections/{collectionId}', 'verb' => 'GET'],
		['name' => 'collection#update', 'url' => '/api/v1/collections/{collectionId}', 'verb' => 'PUT'],
		['name' => 'collection#destroy', 'url' => '/api/v1/collections/{collectionId}', 'verb' => 'DELETE'],
		['name' => 'collection#addItem', 'url' => '/api/v1/collections/{collectionId}/items', 'verb' => 'POST'],
		['name' => 'collection#removeItem', 'url' => '/api/v1/collections/{collectionId}/items/{fileId}', 'verb' => 'DELETE'],
		['name' => 'collection#reorder', 'url' => '/api/v1/collections/{collectionId}/items/reorder', 'verb' => 'POST'],
		['name' => 'collection#grants', 'url' => '/api/v1/collections/{collectionId}/grants', 'verb' => 'GET'],
		['name' => 'collection#addGrant', 'url' => '/api/v1/collections/{collectionId}/grants', 'verb' => 'POST'],
		['name' => 'collection#revokeGrant', 'url' => '/api/v1/collections/{collectionId}/grants/{grantId}', 'verb' => 'DELETE'],
		['name' => 'collection#transfer', 'url' => '/api/v1/collections/{collectionId}/transfer', 'verb' => 'POST'],
		['name' => 'collection#leave', 'url' => '/api/v1/collections/{collectionId}/leave', 'verb' => 'POST'],

		// Kindle clippings import (FM-08) — server-side parsing, preview then commit.
		['name' => 'clippings#preview', 'url' => '/api/v1/clippings/preview', 'verb' => 'POST'],
		['name' => 'clippings#commit', 'url' => '/api/v1/clippings/commit', 'verb' => 'POST'],

		// Reading statistics (FM-10) — per-user, local-only, no telemetry.
		['name' => 'stats#summary', 'url' => '/api/v1/stats/summary', 'verb' => 'GET'],
		['name' => 'stats#log', 'url' => '/api/v1/stats/log', 'verb' => 'GET'],
		['name' => 'stats#addSession', 'url' => '/api/v1/stats/log', 'verb' => 'POST'],
		['name' => 'stats#updateSession', 'url' => '/api/v1/stats/log/{sessionId}', 'verb' => 'PUT'],
		['name' => 'stats#deleteSession', 'url' => '/api/v1/stats/log/{sessionId}', 'verb' => 'DELETE'],
		['name' => 'stats#goals', 'url' => '/api/v1/stats/goals', 'verb' => 'GET'],
		['name' => 'stats#saveGoals', 'url' => '/api/v1/stats/goals', 'verb' => 'PUT'],
		['name' => 'stats#year', 'url' => '/api/v1/stats/year/{year}', 'verb' => 'GET'],
		['name' => 'stats#export', 'url' => '/api/v1/stats/export', 'verb' => 'GET'],


		// Ebook conversion (FM-29) — capability-gated, original never modified.
		['name' => 'conversion#capability', 'url' => '/api/v1/conversions/capability', 'verb' => 'GET'],
		['name' => 'conversion#create', 'url' => '/api/v1/books/{bookId}/conversions', 'verb' => 'POST'],
		['name' => 'conversion#index', 'url' => '/api/v1/books/{bookId}/conversions', 'verb' => 'GET'],
		['name' => 'conversion#show', 'url' => '/api/v1/conversions/{jobId}', 'verb' => 'GET'],
		['name' => 'conversion#cancel', 'url' => '/api/v1/conversions/{jobId}/cancel', 'verb' => 'POST'],
		['name' => 'conversion#download', 'url' => '/api/v1/conversions/{jobId}/download', 'verb' => 'GET'],
		['name' => 'conversion#saveCopy', 'url' => '/api/v1/conversions/{jobId}/save-copy', 'verb' => 'POST'],
		['name' => 'api#probeConverter', 'url' => '/api/v1/admin/conversion/probe', 'verb' => 'POST'],

		// Privacy / lifecycle (FM-25) — own data only; erasure confirmed explicitly.
		['name' => 'userData#export', 'url' => '/api/v1/user/export', 'verb' => 'GET'],
		['name' => 'userData#erase', 'url' => '/api/v1/user/erase', 'verb' => 'POST'],

		// Reader content (FM-05/06) — sanitized chapters, per-request file authority.
		['name' => 'reader#toc', 'url' => '/api/v1/books/{bookId}/reader/toc', 'verb' => 'GET'],
		['name' => 'reader#chapter', 'url' => '/api/v1/books/{bookId}/reader/chapter', 'verb' => 'GET'],
		['name' => 'reader#comicPages', 'url' => '/api/v1/books/{bookId}/comic/pages', 'verb' => 'GET'],
		['name' => 'reader#comicPage', 'url' => '/api/v1/books/{bookId}/comic/page/{index}', 'verb' => 'GET'],

		// Smart scopes (FM-09) — owner-only live shelves.
		['name' => 'smartScope#index', 'url' => '/api/v1/scopes', 'verb' => 'GET'],
		['name' => 'smartScope#create', 'url' => '/api/v1/scopes', 'verb' => 'POST'],
		['name' => 'smartScope#preview', 'url' => '/api/v1/scopes/preview', 'verb' => 'POST'],
		['name' => 'smartScope#show', 'url' => '/api/v1/scopes/{scopeId}', 'verb' => 'GET'],
		['name' => 'smartScope#update', 'url' => '/api/v1/scopes/{scopeId}', 'verb' => 'PUT'],
		['name' => 'smartScope#destroy', 'url' => '/api/v1/scopes/{scopeId}', 'verb' => 'DELETE'],
		['name' => 'smartScope#results', 'url' => '/api/v1/scopes/{scopeId}/results', 'verb' => 'GET'],

		// Cross-app reference snapshots (FM-28) — provenance only, no sibling content.
		['name' => 'externalRef#index', 'url' => '/api/v1/books/{bookId}/references', 'verb' => 'GET'],
		['name' => 'externalRef#create', 'url' => '/api/v1/books/{bookId}/references', 'verb' => 'POST'],
		['name' => 'externalRef#destroy', 'url' => '/api/v1/references/{refId}', 'verb' => 'DELETE'],

		// Email preflight (FM-15) — resolves a Kindle-compatible attachment; never sends.
		['name' => 'email#preflight', 'url' => '/api/v1/email/preflight', 'verb' => 'POST'],

		// Book requests (FM-16) — queue usable without any connector.
		['name' => 'request#index', 'url' => '/api/v1/requests', 'verb' => 'GET'],
		['name' => 'request#create', 'url' => '/api/v1/requests', 'verb' => 'POST'],
		['name' => 'request#show', 'url' => '/api/v1/requests/{requestId}', 'verb' => 'GET'],
		['name' => 'request#join', 'url' => '/api/v1/requests/{requestId}/join', 'verb' => 'POST'],
		['name' => 'request#leave', 'url' => '/api/v1/requests/{requestId}/leave', 'verb' => 'POST'],
		['name' => 'request#approve', 'url' => '/api/v1/requests/{requestId}/approve', 'verb' => 'POST'],
		['name' => 'request#reject', 'url' => '/api/v1/requests/{requestId}/reject', 'verb' => 'POST'],
		['name' => 'request#cancel', 'url' => '/api/v1/requests/{requestId}/cancel', 'verb' => 'POST'],
		['name' => 'request#close', 'url' => '/api/v1/requests/{requestId}/close', 'verb' => 'POST'],
		['name' => 'request#destroy', 'url' => '/api/v1/requests/{requestId}', 'verb' => 'DELETE'],

		// OPDS 1.2 catalog (FM-11) — Basic auth (app password), global toggle default Off.
		['name' => 'opds#root', 'url' => '/opds/', 'verb' => 'GET'],
		['name' => 'opds#all', 'url' => '/opds/all', 'verb' => 'GET'],
		['name' => 'opds#recent', 'url' => '/opds/recent', 'verb' => 'GET'],
		['name' => 'opds#random', 'url' => '/opds/random', 'verb' => 'GET'],
		['name' => 'opds#search', 'url' => '/opds/search', 'verb' => 'GET'],
		['name' => 'opds#searchDescription', 'url' => '/opds/search.xml', 'verb' => 'GET'],
		['name' => 'opds#libraries', 'url' => '/opds/libraries', 'verb' => 'GET'],
		['name' => 'opds#library', 'url' => '/opds/libraries/{libraryId}', 'verb' => 'GET'],
		['name' => 'opds#collections', 'url' => '/opds/collections', 'verb' => 'GET'],
		['name' => 'opds#collection', 'url' => '/opds/collections/{collectionId}', 'verb' => 'GET'],
		['name' => 'opds#authors', 'url' => '/opds/authors', 'verb' => 'GET'],
		['name' => 'opds#download', 'url' => '/opds/books/{bookId}/download', 'verb' => 'GET'],
		['name' => 'opds#downloadFormat', 'url' => '/opds/books/{bookId}/download/{fileId}', 'verb' => 'GET'],
		['name' => 'opds#cover', 'url' => '/opds/books/{bookId}/cover', 'verb' => 'GET'],
	],
];
