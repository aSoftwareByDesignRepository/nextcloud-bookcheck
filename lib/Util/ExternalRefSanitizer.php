<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-28 / AC-28-3 / FC-0.3: validation for cross-app reference snapshots.
 *
 * BookCheck stores only `{source_app, source_ref, display_label,
 * url_snapshot, linked_at, linked_by}` for a sibling object. It never copies
 * sibling business data, never accepts a raw javascript:/data: URL, and only
 * allows known Check-family source apps.
 */
final class ExternalRefSanitizer
{
	public const MAX_LABEL = 255;
	public const MAX_SOURCE_REF = 255;
	public const MAX_URL = 2048;

	/** Known Check-family apps a reference may point at. */
	public const SIBLING_APPS = [
		'learncheck', 'audiocheck', 'memocheck', 'notescheck', 'ticketcheck',
		'surveycheck', 'privacycheck', 'flowcheck', 'vaultcheck',
		'projectcheck', 'customercheck', 'deskcheck', 'bookingcheck',
		'expensecheck', 'invoicecheck', 'carecheck', 'dutycheck',
		'maintenancecheck', 'inventorycheck', 'budgetcheck', 'contractcheck',
	];

	/**
	 * @return array{sourceApp:string,sourceRef:string,displayLabel:string,urlSnapshot:?string}
	 * @throws \InvalidArgumentException with a stable field code
	 */
	public function clean(string $sourceApp, string $sourceRef, string $displayLabel, ?string $urlSnapshot): array
	{
		$sourceApp = strtolower(trim($sourceApp));
		if (!in_array($sourceApp, self::SIBLING_APPS, true)) {
			throw new \InvalidArgumentException('source_app');
		}
		$sourceRef = $this->text($sourceRef, self::MAX_SOURCE_REF);
		if ($sourceRef === '') {
			throw new \InvalidArgumentException('source_ref');
		}
		$displayLabel = $this->text($displayLabel, self::MAX_LABEL);
		if ($displayLabel === '') {
			throw new \InvalidArgumentException('display_label');
		}
		return [
			'sourceApp' => $sourceApp,
			'sourceRef' => $sourceRef,
			'displayLabel' => $displayLabel,
			'urlSnapshot' => $urlSnapshot !== null && trim($urlSnapshot) !== '' ? $this->url($urlSnapshot) : null,
		];
	}

	/** Only absolute http(s) URLs without control characters or credentials. */
	public function url(string $url): string
	{
		$url = trim($url);
		$url = preg_replace('/[\x00-\x1F\x7F]/u', '', $url) ?? '';
		if ($url === '' || mb_strlen($url) > self::MAX_URL) {
			throw new \InvalidArgumentException('url_snapshot');
		}
		$parts = parse_url($url);
		if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
			throw new \InvalidArgumentException('url_snapshot');
		}
		if (!in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)) {
			throw new \InvalidArgumentException('url_snapshot');
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new \InvalidArgumentException('url_snapshot');
		}
		return $url;
	}

	private function text(string $value, int $max): string
	{
		$value = str_replace(["\r", "\n", "\0"], [' ', ' ', ''], trim($value));
		$value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
		$value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
		return mb_substr($value, 0, $max);
	}
}
