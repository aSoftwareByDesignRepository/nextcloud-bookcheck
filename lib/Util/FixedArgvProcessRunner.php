<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-29 / AC-29-4/5 / TM-29 / NN-19: the only place BookCheck starts a
 * converter process.
 *
 * - array argv only (never a shell string, never user-controlled flags),
 * - executable must be an absolute path to an executable file,
 * - minimal explicit environment (nothing inherited from the web request),
 * - stdin closed, cwd pinned by the caller,
 * - stdout/stderr byte-capped,
 * - timeout enforced with a process-group SIGKILL where the platform allows.
 */
final class FixedArgvProcessRunner
{
	public const MAX_STDOUT_BYTES = 65536;
	public const MAX_STDERR_BYTES = 65536;

	/**
	 * @param list<string> $argv argv[0] is the absolute executable path
	 * @param array<string,string> $env complete environment (not merged)
	 * @param int $maxStdoutBytes caller cap; the default keeps the converter limit
	 * @return array{exitCode:int,timedOut:bool,stdout:string,stderr:string}
	 */
	public function run(array $argv, string $cwd, array $env, int $timeoutSeconds, int $maxStdoutBytes = self::MAX_STDOUT_BYTES): array
	{
		$maxStdoutBytes = max(1, $maxStdoutBytes);
		if ($argv === [] || !is_string($argv[0])) {
			throw new \InvalidArgumentException('A converter executable is required.');
		}
		$binary = $argv[0];
		if (!str_starts_with($binary, '/') || !is_file($binary) || !is_executable($binary)) {
			throw new \InvalidArgumentException('The converter executable is not a valid absolute executable path.');
		}
		if ($timeoutSeconds < 1) {
			throw new \InvalidArgumentException('A positive timeout is required.');
		}
		foreach ($argv as $arg) {
			if (!is_string($arg) || str_contains($arg, "\0")) {
				throw new \InvalidArgumentException('Invalid converter argument.');
			}
		}
		$cwd = $cwd !== '' ? $cwd : sys_get_temp_dir();
		if (!is_dir($cwd)) {
			throw new \InvalidArgumentException('The converter working directory does not exist.');
		}

		[$finalArgv, $setsidPidIndex] = $this->wrapWithSetsid($argv);

		$descriptors = [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];
		$process = proc_open($finalArgv, $descriptors, $pipes, $cwd, $env);
		if (!is_resource($process)) {
			throw new \RuntimeException('The converter process could not be started.');
		}

		$pid = (int)proc_get_status($process)['pid'];
		$stdout = '';
		$stderr = '';
		$timedOut = false;
		$deadline = microtime(true) + $timeoutSeconds;

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		try {
			while (true) {
				$remaining = $deadline - microtime(true);
				if ($remaining <= 0) {
					$timedOut = true;
					$this->killProcessGroup($process, $pid, $setsidPidIndex !== null);
					break;
				}
				$read = array_values(array_filter([$pipes[1], $pipes[2]], static fn($p): bool => is_resource($p) && !feof($p)));
				if ($read === []) {
					$status = proc_get_status($process);
					if (!$status['running']) {
						break;
					}
					usleep(20000);
					continue;
				}
				$write = null;
				$except = null;
				$wait = (int)min(200000, max(1000, $remaining * 1_000_000));
				$ready = @stream_select($read, $write, $except, 0, $wait);
				if ($ready === false) {
					break;
				}
				foreach ($read as $stream) {
					$chunk = fread($stream, 8192);
					if ($chunk === false || $chunk === '') {
						continue;
					}
					if ($stream === $pipes[1] && strlen($stdout) < $maxStdoutBytes) {
						$stdout .= substr($chunk, 0, $maxStdoutBytes - strlen($stdout));
					} elseif ($stream === $pipes[2] && strlen($stderr) < self::MAX_STDERR_BYTES) {
						$stderr .= substr($chunk, 0, self::MAX_STDERR_BYTES - strlen($stderr));
					}
				}
			}
			foreach ([1, 2] as $fd) {
				if (is_resource($pipes[$fd])) {
					$rest = stream_get_contents($pipes[$fd], ($fd === 1 ? $maxStdoutBytes : self::MAX_STDERR_BYTES) - strlen($fd === 1 ? $stdout : $stderr));
					if (is_string($rest) && $rest !== '') {
						if ($fd === 1) {
							$stdout .= substr($rest, 0, $maxStdoutBytes - strlen($stdout));
						} else {
							$stderr .= substr($rest, 0, self::MAX_STDERR_BYTES - strlen($stderr));
						}
					}
					fclose($pipes[$fd]);
				}
			}
			$exitCode = proc_close($process);
		} finally {
			foreach ([1, 2] as $fd) {
				if (isset($pipes[$fd]) && is_resource($pipes[$fd])) {
					fclose($pipes[$fd]);
				}
			}
			if (is_resource($process)) {
				// Timed-out processes were killed above; reap the handle.
				@proc_close($process);
			}
		}

		if ($timedOut) {
			$exitCode = -9;
		}

		return [
			'exitCode' => (int)$exitCode,
			'timedOut' => $timedOut,
			'stdout' => $stdout,
			'stderr' => $stderr,
		];
	}

	/**
	 * Put the child in its own process group/session so a timeout kills the
	 * whole tree and never the web server's own process group.
	 *
	 * @param list<string> $argv
	 * @return array{0:list<string>,1:?int} wrapped argv and the index of the real pid
	 */
	private function wrapWithSetsid(array $argv): array
	{
		$setsid = '/usr/bin/setsid';
		if (is_executable($setsid) && function_exists('posix_kill')) {
			return [array_merge([$setsid], $argv), 0];
		}
		return [$argv, null];
	}

	private function killProcessGroup($process, int $pid, bool $groupIsolated): void
	{
		$sigkill = 9;
		if ($groupIsolated && $pid > 1 && function_exists('posix_kill')) {
			// setsid execs the converter as the session leader: pgid == pid.
			@posix_kill(-$pid, $sigkill);
		}
		@proc_terminate($process, $sigkill);
		// Give the kernel a moment to reap, then stop waiting.
		usleep(50000);
	}
}
