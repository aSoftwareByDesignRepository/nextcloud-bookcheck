<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\SettingsService;
use OCA\BookCheck\Util\FixedArgvProcessRunner;
use OCA\BookCheck\Util\SevenZipComicArchive;
use PHPUnit\Framework\TestCase;

/**
 * The 7z process is replaced by a shell script, so argv construction, listing
 * parsing, output caps and failure handling are deterministic in CI without a
 * 7z binary. The real binary is exercised in the live browser pass.
 */
final class SevenZipComicArchiveTest extends TestCase
{
	/** @var list<string> */
	private array $tmp = [];

	protected function tearDown(): void
	{
		foreach ($this->tmp as $path) {
			@unlink($path);
		}
		$this->tmp = [];
	}

	private function script(string $body): string
	{
		$path = sys_get_temp_dir() . '/bkc-7z-' . bin2hex(random_bytes(5)) . '.sh';
		file_put_contents($path, "#!/bin/sh\n" . $body);
		chmod($path, 0755);
		$this->tmp[] = $path;
		return $path;
	}

	private function archive(string $binary, array $candidates = []): SevenZipComicArchive
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('getString')->willReturn($binary);
		return new SevenZipComicArchive(new FixedArgvProcessRunner(), $settings, $candidates);
	}

	private function archiveFile(): string
	{
		$path = sys_get_temp_dir() . '/bkc-comic-' . bin2hex(random_bytes(5)) . '.cb7';
		file_put_contents($path, 'archive-bytes');
		$this->tmp[] = $path;
		return $path;
	}

	public function testParseListingSkipsHeaderAndDirectories(): void
	{
		$output = <<<'OUT'
7-Zip 23.01 (x64) : Copyright (c) 1999-2023 Igor Pavlov : 2023-06-20

Listing archive: comic.7z

--
Path = comic.7z
Type = 7z
Physical Size = 323

----------
Path = folder
Size = 0
Folder = +

Path = page-01.png
Size = 179
Folder = -

Path = notes.txt
Size = 12

OUT;
		$this->assertSame(
			[['name' => 'page-01.png', 'size' => 179], ['name' => 'notes.txt', 'size' => 12]],
			SevenZipComicArchive::parseListing($output),
		);
	}

	public function testParseListingOfEmptyOutput(): void
	{
		$this->assertSame([], SevenZipComicArchive::parseListing(''));
		$this->assertSame([], SevenZipComicArchive::parseListing("7-Zip header only\n--\nPath = x\n"));
	}

	public function testNoCandidateMeansNoExtractor(): void
	{
		$archive = $this->archive('', []);
		$this->assertNull($archive->binaryPath());
		$this->assertNull($archive->entries($this->archiveFile()));
		$this->assertNull($archive->read($this->archiveFile(), 'page-01.png', 100));
	}

	public function testEntriesParsesTheBinaryListing(): void
	{
		$binary = $this->script(<<<'SH'
if [ "$1" = "l" ]; then
	cat <<'OUT'
7-Zip
----------
Path = page-01.png
Size = 179

Path = page-02.png
Size = 180
OUT
else
	printf 'PAGE'
fi
SH);
		$entries = $this->archive($binary)->entries($this->archiveFile());
		$this->assertSame([['name' => 'page-01.png', 'size' => 179], ['name' => 'page-02.png', 'size' => 180]], $entries);
	}

	public function testReadPassesLiteralEntryAndCapsOutput(): void
	{
		$log = sys_get_temp_dir() . '/bkc-7z-argv-' . bin2hex(random_bytes(5));
		$this->tmp[] = $log;
		$binary = $this->script("printf '%s\\n' \"\$@\" > " . escapeshellarg($log) . "\nprintf 'PAGEBYTES'\n");
		$archivePath = $this->archiveFile();
		$entry = 'page [01] #1.png';
		$this->assertSame('PAGEBYTES', $this->archive($binary)->read($archivePath, $entry, 100));
		$argv = explode("\n", (string)file_get_contents($log));
		$this->assertContains('-spd', $argv, 'wildcard matching must be disabled');
		$this->assertContains('--', $argv);
		$this->assertContains($archivePath, $argv);
		$this->assertContains($entry, $argv, 'the entry name is one literal argument');
	}

	public function testReadRejectsOutputOverTheCap(): void
	{
		$binary = $this->script("printf '0123456789ABCDEF'\n");
		$this->assertNull($this->archive($binary)->read($this->archiveFile(), 'page.png', 10));
	}

	public function testReadRejectsEntriesThatLookLikeSwitchesOrListfiles(): void
	{
		$log = sys_get_temp_dir() . '/bkc-7z-argv-' . bin2hex(random_bytes(5));
		$this->tmp[] = $log;
		$binary = $this->script("printf '%s\\n' \"\$@\" > " . escapeshellarg($log) . "\nprintf 'X'\n");
		$archive = $this->archive($binary);
		$this->assertNull($archive->read($this->archiveFile(), '@/etc/passwd', 10));
		$this->assertNull($archive->read($this->archiveFile(), '-i!*', 10));
		$this->assertFileDoesNotExist($log, 'the binary must never be started for a rejected entry');
	}

	public function testNonZeroExitIsAnEmptyListing(): void
	{
		$binary = $this->script("exit 3\n");
		$this->assertSame([], $this->archive($binary)->entries($this->archiveFile()));
		$this->assertNull($this->archive($binary)->read($this->archiveFile(), 'page.png', 10));
	}
}
