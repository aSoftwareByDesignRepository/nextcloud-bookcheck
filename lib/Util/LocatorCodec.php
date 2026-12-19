<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-07: canonical locator v1 contract shared by web, companion, Kobo and
 * KOReader paths.
 *
 * Shape: {v, kind, fileId, format, href, cfi, fragment, progression,
 * page, scroll, overlayFragment, deviceId, clientTimestamp}
 *
 * Unknown keys are dropped (mass-assignment guard), scalar types are
 * enforced, strings are length-capped and progression is clamped to 0..1.
 * A locator that carries no usable position is rejected.
 */
final class LocatorCodec
{
	public const VERSION = 1;

	/** @var list<string> */
	public const KINDS = ['epub', 'pdf', 'comic', 'magazine', 'djvu', 'mobi', 'fb2', 'read-along', 'koreader', 'kobo', 'generic'];

	private const MAX_STRING = 4096;

	/**
	 * @param array<string,mixed> $input
	 * @return array{v:int,kind:string,fileId:int|null,format:string|null,href:string|null,cfi:string|null,fragment:string|null,progression:float|null,page:int|null,scroll:float|null,overlayFragment:string|null,deviceId:string|null,clientTimestamp:int|null}
	 * @throws \InvalidArgumentException with field name as message suffix
	 */
	public function normalize(array $input): array
	{
		$kindRaw = $input['kind'] ?? null;
		$kind = strtolower(trim(is_string($kindRaw) ? $kindRaw : 'generic'));
		if (!in_array($kind, self::KINDS, true)) {
			$kind = 'generic';
		}

		$progression = null;
		$progressionRaw = $input['progression'] ?? null;
		if (is_int($progressionRaw) || is_float($progressionRaw) || (is_string($progressionRaw) && is_numeric($progressionRaw))) {
			$progression = max(0.0, min(1.0, (float)$progressionRaw));
		}

		$page = null;
		$pageRaw = $input['page'] ?? null;
		if (is_int($pageRaw) || (is_string($pageRaw) && is_numeric($pageRaw))) {
			$page = max(0, (int)$pageRaw);
		}

		$scroll = null;
		$scrollRaw = $input['scroll'] ?? null;
		if (is_int($scrollRaw) || is_float($scrollRaw) || (is_string($scrollRaw) && is_numeric($scrollRaw))) {
			$scroll = max(0.0, (float)$scrollRaw);
		}

		$fileId = null;
		$fileIdRaw = $input['fileId'] ?? null;
		if (is_int($fileIdRaw) || (is_string($fileIdRaw) && ctype_digit($fileIdRaw))) {
			$fileId = (int)$fileIdRaw;
			if ($fileId < 1) {
				$fileId = null;
			}
		}

		$locator = [
			'v' => self::VERSION,
			'kind' => $kind,
			'fileId' => $fileId,
			'format' => $this->optionalString($input['format'] ?? null),
			'href' => $this->optionalString($input['href'] ?? null),
			'cfi' => $this->optionalString($input['cfi'] ?? null),
			'fragment' => $this->optionalString($input['fragment'] ?? null),
			'progression' => $progression,
			'page' => $page,
			'scroll' => $scroll,
			'overlayFragment' => $this->optionalString($input['overlayFragment'] ?? null),
			'deviceId' => $this->optionalString($input['deviceId'] ?? null),
			'clientTimestamp' => $this->optionalInt($input['clientTimestamp'] ?? null),
		];

		$hasPosition = $locator['cfi'] !== null
			|| $locator['fragment'] !== null
			|| $locator['href'] !== null
			|| $locator['page'] !== null
			|| $locator['progression'] !== null
			|| $locator['overlayFragment'] !== null;
		if (!$hasPosition) {
			throw new \InvalidArgumentException('locator');
		}

		return $locator;
	}

	private function optionalInt(mixed $value): ?int
	{
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && is_numeric($value)) {
			return (int)$value;
		}
		return null;
	}

	private function optionalString(mixed $value): ?string
	{
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		return mb_substr($value, 0, self::MAX_STRING);
	}
}
