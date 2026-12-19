<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCP\IL10N;

/**
 * Single source of truth for BookCheck settings sub-pages.
 *
 * Artifacts that stay in sync (pinned by SettingsSectionCatalogTest):
 *  - appinfo/routes.php `{section}` route
 *  - PageController validation, titles, sidebar children and chip labels
 *  - templates/pages/settings.php branches
 */
final class SettingsSectionCatalog
{
	public const DEFAULT_SECTION = 'reading';

	/** @var list<string> ordered; drives sidebar and chip bar */
	public const SECTIONS = [
		'reading', 'library', 'privacy',
		'access', 'sharing', 'opds', 'conversion',
		'dock', 'metadata', 'kobo', 'koreader', 'hardcover', 'email', 'requests', 'ai', 'agent',
	];

	/** @var list<string> app-admin only */
	public const ADMIN_SECTIONS = [
		'access', 'sharing', 'opds', 'conversion',
		'dock', 'metadata', 'kobo', 'koreader', 'hardcover', 'email', 'requests', 'ai', 'agent',
	];

	public function isSection(string $section): bool
	{
		return in_array($section, self::SECTIONS, true);
	}

	public function requiresAdmin(string $section): bool
	{
		return in_array($section, self::ADMIN_SECTIONS, true);
	}

	public function label(IL10N $l, string $section): string
	{
		return match ($section) {
			'reading' => $l->t('Reading'),
			'library' => $l->t('Library'),
			'privacy' => $l->t('Privacy'),
			'access' => $l->t('Access'),
			'sharing' => $l->t('Sharing'),
			'opds' => $l->t('OPDS'),
			'conversion' => $l->t('Conversion'),
			'dock' => $l->t('Library Dock'),
			'metadata' => $l->t('Metadata'),
			'kobo' => $l->t('Kobo'),
			'koreader' => $l->t('KOReader'),
			'hardcover' => $l->t('Hardcover'),
			'email' => $l->t('Email'),
			'requests' => $l->t('Book requests'),
			'ai' => $l->t('AI'),
			'agent' => $l->t('AI access (MCP)'),
			default => $l->t('Settings'),
		};
	}

	public function navLabel(IL10N $l, string $section): string
	{
		return match ($section) {
			'library' => $l->t('Library folders'),
			'requests' => $l->t('Request sources'),
			default => $this->label($l, $section),
		};
	}

	/**
	 * Distinct sidebar icon per section (IconCatalog name). All values are
	 * checked against the catalog by SettingsSectionCatalogTest.
	 */
	public function icon(string $section): string
	{
		return match ($section) {
			'reading' => 'play',
			'library' => 'library',
			'privacy' => 'lock',
			'access' => 'users',
			'sharing' => 'handshake',
			'opds' => 'link',
			'conversion' => 'repeat',
			'dock' => 'inbox',
			'metadata' => 'file-text',
			'kobo' => 'rotate-cw',
			'koreader' => 'lines',
			'hardcover' => 'heart-handshake',
			'email' => 'paperclip',
			'requests' => 'clipboard-list',
			'ai' => 'sparkles',
			'agent' => 'blocks',
			default => 'settings',
		};
	}

	public function help(IL10N $l, string $section): string
	{
		return match ($section) {
			'reading' => $l->t('Reader defaults and completion thresholds.'),
			'library' => $l->t('Library folders and where your books come from.'),
			'privacy' => $l->t('Export or erase your BookCheck data.'),
			'access' => $l->t('Who can use BookCheck, and who administers it.'),
			'sharing' => $l->t('Whether collections can be shared with people and groups.'),
			'opds' => $l->t('A catalog your e-reader apps can browse.'),
			'conversion' => $l->t('Ebook conversion and the optional local tools.'),
			'dock' => $l->t('Review incoming files before they join a library.'),
			'metadata' => $l->t('Metadata providers and match rules.'),
			'kobo' => $l->t('Sync with Kobo e-readers.'),
			'koreader' => $l->t('Sync with KOReader devices.'),
			'hardcover' => $l->t('Sync reading state with Hardcover.'),
			'email' => $l->t('Send books to Kindle or any email address.'),
			'requests' => $l->t('Sources and download clients for book requests.'),
			'ai' => $l->t('AI story guides and summaries.'),
			'agent' => $l->t('Scoped access for AI assistants and MCP clients.'),
			default => $l->t('BookCheck settings.'),
		};
	}
}
