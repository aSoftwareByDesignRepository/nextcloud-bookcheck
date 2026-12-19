<?php

declare(strict_types=1);

/**
 * Canonical store / product links for the in-app “Get the app” page.
 *
 * Security notes (auditor-facing):
 * - Destinations are compile-time constants only — never request/user input.
 * - Consumers must open external https URLs with rel="noopener noreferrer"
 *   and target="_blank".
 * - The store link is only rendered when the listing actually exists
 *   (PLAY_LISTED); a 404 store URL is a dead end, not a call to action.
 *
 * @copyright Copyright (c) 2026, Software by Design GbR
 * @license AGPL-3.0-or-later
 */

namespace OCA\BookCheck\Support;

final class MobileAppLinks
{
	public const PLAY_STORE_PACKAGE_ID = 'de.softwarebydesign.bookcheck';
	public const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=de.softwarebydesign.bookcheck';
	public const APP_STORE_LISTED = false;
	/** Verified 2026-12-19: the Play listing returned 404. Flip with the listing. */
	public const PLAY_LISTED = false;

	public const SITE_ORIGIN = 'https://nextcloud.software-by-design.de';
	public const APPS_PAGE_PATH = '/en/apps.html';
	public const APPS_PAGE_PATH_DE = '/de/apps.html';

	public function playStoreUrl(): ?string
	{
		return self::PLAY_LISTED ? self::PLAY_STORE_URL : null;
	}

	public function playStorePackageId(): string
	{
		return self::PLAY_STORE_PACKAGE_ID;
	}

	public function playListed(): bool
	{
		return self::PLAY_LISTED;
	}

	public function appStoreListed(): bool
	{
		return self::APP_STORE_LISTED;
	}

	public function appsPageUrl(string $languageCode): string
	{
		return self::SITE_ORIGIN . ($this->isGermanLocale($languageCode) ? self::APPS_PAGE_PATH_DE : self::APPS_PAGE_PATH);
	}

	public function isGermanLocale(string $languageCode): bool
	{
		$lang = strtolower(str_replace('_', '-', trim($languageCode)));
		return $lang === 'de' || str_starts_with($lang, 'de-');
	}
}
