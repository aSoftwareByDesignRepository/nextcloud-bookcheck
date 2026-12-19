<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-05 / AC-05-6: reader appearance preferences, validated on the server.
 * Stored per user in `bkc_preferences` so web and companion agree.
 */
final class ReaderPreferences
{
	public const DEFAULTS = [
		'theme' => 'light',
		'fontSize' => 18,
		'lineHeight' => 1.6,
		'fontFamily' => 'serif',
		'justify' => false,
	];

	/** @var list<string> */
	public const THEMES = ['light', 'sepia', 'dark'];

	/** @var list<string> */
	public const FONT_FAMILIES = ['serif', 'sans', 'dyslexic'];

	/**
	 * @param array<string,mixed> $input
	 * @return array{theme:string,fontSize:int,lineHeight:float,fontFamily:string,justify:bool}
	 * @throws \InvalidArgumentException with the field name
	 */
	public function validate(array $input): array
	{
		$out = self::DEFAULTS;

		if (array_key_exists('theme', $input)) {
			$themeRaw = $input['theme'];
			$theme = is_string($themeRaw) ? $themeRaw : '';
			if (!in_array($theme, self::THEMES, true)) {
				throw new \InvalidArgumentException('theme');
			}
			$out['theme'] = $theme;
		}
		if (array_key_exists('fontSize', $input)) {
			$sizeRaw = $input['fontSize'];
			if (!is_int($sizeRaw) && !(is_string($sizeRaw) && is_numeric($sizeRaw))) {
				throw new \InvalidArgumentException('fontSize');
			}
			$size = (int)$sizeRaw;
			if ($size < 14 || $size > 28) {
				throw new \InvalidArgumentException('fontSize');
			}
			$out['fontSize'] = $size;
		}
		if (array_key_exists('lineHeight', $input)) {
			$heightRaw = $input['lineHeight'];
			if (!is_int($heightRaw) && !is_float($heightRaw) && !(is_string($heightRaw) && is_numeric($heightRaw))) {
				throw new \InvalidArgumentException('lineHeight');
			}
			$height = (float)$heightRaw;
			if ($height < 1.2 || $height > 2.0) {
				throw new \InvalidArgumentException('lineHeight');
			}
			$out['lineHeight'] = round($height, 2);
		}
		if (array_key_exists('fontFamily', $input)) {
			$familyRaw = $input['fontFamily'];
			$family = is_string($familyRaw) ? $familyRaw : '';
			if (!in_array($family, self::FONT_FAMILIES, true)) {
				throw new \InvalidArgumentException('fontFamily');
			}
			$out['fontFamily'] = $family;
		}
		if (array_key_exists('justify', $input)) {
			$out['justify'] = $input['justify'] === true || $input['justify'] === 1 || $input['justify'] === '1' || $input['justify'] === 'true';
		}

		return $out;
	}

	/**
	 * Merge a stored (possibly partial/old) preference blob with defaults and
	 * re-validate, so a corrupt stored value can never break the reader.
	 *
	 * @param array<string,mixed> $stored
	 */
	public function fromStored(array $stored): array
	{
		try {
			return $this->validate($stored);
		} catch (\InvalidArgumentException) {
			return self::DEFAULTS;
		}
	}
}
