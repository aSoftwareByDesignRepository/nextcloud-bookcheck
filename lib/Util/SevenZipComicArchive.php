<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

use OCA\BookCheck\Service\SettingsService;

/**
 * Optional fixed-argv extraction for CBR/CB7 comics.
 *
 * Nextcloud hosts do not ship a RAR/7z decoder, so this path is opt-in: an
 * admin points `comic_extractor_path` at a 7z binary (official 7-Zip reads
 * both RAR and 7z). Without it the reader keeps its honest download fallback.
 *
 * Security (TM-29 pattern, same as the converter):
 * - array argv only, absolute executable path, no user-controlled flags;
 * - closed environment allowlist;
 * - wildcard matching disabled (`-spd`) so an entry name is a literal;
 * - stdout byte-capped, timeout enforced, nothing extracted to disk.
 */
final class SevenZipComicArchive
{
	public const LIST_TIMEOUT_SECONDS = 30;
	public const READ_TIMEOUT_SECONDS = 60;
	public const MAX_LIST_BYTES = 4 * 1024 * 1024;

	/** @var list<string> */
	public const CANDIDATES = [
		'/usr/bin/7z',
		'/usr/bin/7zz',
		'/usr/bin/7za',
		'/usr/local/bin/7z',
		'/usr/local/bin/7zz',
	];

	public function __construct(
		private FixedArgvProcessRunner $runner,
		private SettingsService $settings,
		/** @var list<string> */
		private array $candidates = self::CANDIDATES,
	) {
	}

	public function binaryPath(): ?string
	{
		$configured = trim($this->settings->getString('comic_extractor_path', ''));
		if ($configured !== '' && str_starts_with($configured, '/') && is_file($configured) && is_executable($configured)) {
			return $configured;
		}
		foreach ($this->candidates as $candidate) {
			if (is_file($candidate) && is_executable($candidate)) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * @return list<array{name:string,size:int}>|null null when no extractor is available
	 */
	public function entries(string $archivePath): ?array
	{
		$binary = $this->binaryPath();
		if ($binary === null) {
			return null;
		}
		$result = $this->runner->run(
			[$binary, 'l', '-slt', '-bd', '--', $archivePath],
			$this->workDir(),
			$this->environment(),
			self::LIST_TIMEOUT_SECONDS,
			self::MAX_LIST_BYTES,
		);
		if ($result['timedOut'] || $result['exitCode'] !== 0) {
			return [];
		}
		return self::parseListing($result['stdout']);
	}

	public function read(string $archivePath, string $entry, int $maxBytes): ?string
	{
		$binary = $this->binaryPath();
		if ($binary === null || $entry === '' || str_contains($entry, "\0") || $maxBytes < 1) {
			return null;
		}
		// 7z parses a bare argument starting with '@' as a listfile and '-'
		// as a switch; an archive entry must never reach those parsers.
		if (str_starts_with($entry, '@') || str_starts_with($entry, '-')) {
			return null;
		}
		$result = $this->runner->run(
			[$binary, 'e', '-so', '-bd', '-y', '-spd', '--', $archivePath, $entry],
			$this->workDir(),
			$this->environment(),
			self::READ_TIMEOUT_SECONDS,
			$maxBytes + 1,
		);
		if ($result['timedOut'] || $result['exitCode'] !== 0 || strlen($result['stdout']) > $maxBytes) {
			return null;
		}
		return $result['stdout'];
	}

	/**
	 * Parse `7z l -slt` output. Only entries after the header separator are
	 * returned; directories are skipped. Pure function so it is testable
	 * without a 7z binary.
	 *
	 * @return list<array{name:string,size:int}>
	 */
	public static function parseListing(string $output): array
	{
		$afterSeparator = false;
		$entries = [];
		$current = [];
		$flush = static function () use (&$current, &$entries): void {
			$name = $current['Path'] ?? null;
			if (is_string($name) && $name !== '' && ($current['Folder'] ?? '-') !== '+') {
				$entries[] = ['name' => $name, 'size' => max(0, (int)($current['Size'] ?? 0))];
			}
			$current = [];
		};
		foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
			$trimmed = trim($line);
			if (!$afterSeparator) {
				if (preg_match('/^-{5,}$/', $trimmed) === 1) {
					$afterSeparator = true;
				}
				continue;
			}
			if ($trimmed === '') {
				$flush();
				continue;
			}
			$position = strpos($line, ' = ');
			if ($position === false) {
				continue;
			}
			$current[substr($line, 0, $position)] = substr($line, $position + 3);
		}
		$flush();
		return $entries;
	}

	private function workDir(): string
	{
		return sys_get_temp_dir();
	}

	/** @return array<string,string> */
	private function environment(): array
	{
		$home = $this->workDir();
		return [
			'PATH' => '/usr/bin:/bin',
			'HOME' => $home,
			'TMPDIR' => $home,
			'LANG' => 'C.UTF-8',
			'LC_ALL' => 'C.UTF-8',
		];
	}
}
