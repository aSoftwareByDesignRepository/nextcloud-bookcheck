<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-29 / AC-29-4/5: builds the fixed converter invocation.
 *
 * The argv is always: [absolute binary, temp input, temp output, ...fixed
 * preset]. No user data ever becomes a flag. The environment is a closed
 * allowlist: no request variables, no proxy credentials, no Nextcloud
 * secrets; Calibre gets an empty isolated config directory.
 */
final class EbookConvertAdapter
{
	/** @var list<string> */
	public const ENV_ALLOWLIST = ['PATH', 'HOME', 'CALIBRE_CONFIG_DIRECTORY', 'LANG', 'LC_ALL', 'TMPDIR'];

	/**
	 * @return array{argv:list<string>,env:array<string,string>}
	 */
	public function buildInvocation(
		string $binaryPath,
		string $inputPath,
		string $outputPath,
		string $target,
		string $jobTempDir,
		ConversionMatrix $matrix,
	): array {
		$binaryPath = trim($binaryPath);
		if ($binaryPath === '' || !str_starts_with($binaryPath, '/')) {
			throw new \InvalidArgumentException('converter_path');
		}
		$jobTempDir = rtrim($jobTempDir, '/');
		if ($jobTempDir === '' || !str_starts_with($jobTempDir, '/')) {
			throw new \InvalidArgumentException('converter_cwd');
		}

		$argv = array_merge(
			[$binaryPath, $inputPath, $outputPath],
			$matrix->presetFor($target),
		);

		$env = [
			'PATH' => '/usr/bin:/bin',
			'HOME' => $jobTempDir,
			'CALIBRE_CONFIG_DIRECTORY' => $jobTempDir . '/calibre-config',
			'LANG' => 'C.UTF-8',
			'LC_ALL' => 'C.UTF-8',
			'TMPDIR' => $jobTempDir,
		];

		return ['argv' => $argv, 'env' => $env];
	}

	/**
	 * Probe `--version` with a ≤2 s timeout and return a sanitized short
	 * version string, or null when the binary is unusable.
	 */
	public function probeVersion(string $binaryPath, FixedArgvProcessRunner $runner, string $jobTempDir): ?string
	{
		try {
			$result = $runner->run([$binaryPath, '--version'], $jobTempDir, [
				'PATH' => '/usr/bin:/bin',
				'HOME' => $jobTempDir,
				'CALIBRE_CONFIG_DIRECTORY' => $jobTempDir . '/calibre-config',
				'LANG' => 'C.UTF-8',
			], 2);
		} catch (\Throwable) {
			return null;
		}
		if ($result['timedOut'] || $result['exitCode'] !== 0) {
			return null;
		}
		$line = trim(strtok($result['stdout'] !== '' ? $result['stdout'] : $result['stderr'], "\n") ?: '');
		if ($line === '') {
			return null;
		}
		// Keep only a short printable token: never echo paths or full banners.
		$line = preg_replace('/[^\x20-\x7E]/', '', $line) ?? '';
		return mb_substr(trim($line), 0, 64);
	}
}
