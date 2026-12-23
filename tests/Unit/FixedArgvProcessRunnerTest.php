<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\FixedArgvProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * FM-29 / AC-29-4/5: fixed-argv execution, env isolation, caps, timeout kill.
 */
final class FixedArgvProcessRunnerTest extends TestCase
{
	private FixedArgvProcessRunner $runner;
	/** @var list<string> */
	private array $tmp = [];

	protected function setUp(): void
	{
		$this->runner = new FixedArgvProcessRunner();
	}

	protected function tearDown(): void
	{
		foreach ($this->tmp as $path) {
			@unlink($path);
		}
		$this->tmp = [];
	}

	private function script(string $body): string
	{
		$path = sys_get_temp_dir() . '/bkc-runner-' . bin2hex(random_bytes(5)) . '.sh';
		file_put_contents($path, "#!/bin/sh\n" . $body);
		chmod($path, 0755);
		$this->tmp[] = $path;
		return $path;
	}

	public function testRunsArrayArgvWithoutShellInterpretation(): void
	{
		$script = $this->script('printf "%s\\n" "$@"');
		$result = $this->runner->run([$script, 'a b', '; rm -rf /', '$(whoami)'], sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin'], 10);
		self::assertSame(0, $result['exitCode']);
		self::assertFalse($result['timedOut']);
		self::assertSame("a b\n; rm -rf /\n\$(whoami)\n", $result['stdout'], 'arguments are passed literally, never shell-expanded');
	}

	public function testEnvironmentIsExactlyWhatTheCallerPassed(): void
	{
		putenv('BKC_SENTINEL_SECRET=leak-me');
		$script = $this->script('env | sort');
		$result = $this->runner->run([$script], sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin', 'HOME' => '/tmp'], 10);
		putenv('BKC_SENTINEL_SECRET');
		self::assertStringContainsString('HOME=/tmp', $result['stdout']);
		self::assertStringNotContainsString('BKC_SENTINEL_SECRET', $result['stdout'], 'request environment is never inherited');
	}

	public function testOutputIsByteCapped(): void
    {
		$script = $this->script('yes A | head -c 2000000');
		$result = $this->runner->run([$script], sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin'], 20);
		self::assertLessThanOrEqual(FixedArgvProcessRunner::MAX_STDOUT_BYTES, strlen($result['stdout']));
	}

	public function testTimeoutKillsTheWholeProcessGroup(): void
	{
		$pidFile = sys_get_temp_dir() . '/bkc-child-' . bin2hex(random_bytes(5)) . '.pid';
		$this->tmp[] = $pidFile;
		$script = $this->script('sleep 100 & echo $! > ' . escapeshellarg($pidFile) . '; wait');
		$start = microtime(true);
		$result = $this->runner->run([$script], sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin'], 1);
		$elapsed = microtime(true) - $start;
		self::assertTrue($result['timedOut']);
		self::assertLessThan(8, $elapsed, 'timeout returns promptly');
		$childPid = (int)trim((string)@file_get_contents($pidFile));
		self::assertGreaterThan(0, $childPid);
		usleep(200000);
		$alive = false;
		if (function_exists('posix_kill') && @posix_kill($childPid, 0)) {
			// A killed orphan lingers as a zombie until PID 1 reaps it; that
			// is dead, not alive, and posix_kill(pid, 0) still succeeds on it.
			$stat = @file_get_contents('/proc/' . $childPid . '/stat');
			$alive = $stat === false
				|| !preg_match('/^\d+ \(.*\) ([A-Z])/', $stat, $state)
				|| $state[1] !== 'Z';
		}
		self::assertFalse($alive, 'the grandchild sleep must be killed with the process group');
	}

	public function testNonExecutableIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->runner->run(['/tmp/definitely-not-a-binary'], sys_get_temp_dir(), [], 5);
	}

	public function testRelativeExecutableIsRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->runner->run(['ebook-convert', 'in', 'out'], sys_get_temp_dir(), [], 5);
	}

	public function testNonZeroExitCodeIsReported(): void
	{
		$script = $this->script('echo boom >&2; exit 3');
		$result = $this->runner->run([$script], sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin'], 10);
		self::assertSame(3, $result['exitCode']);
		self::assertStringContainsString('boom', $result['stderr']);
	}
}
