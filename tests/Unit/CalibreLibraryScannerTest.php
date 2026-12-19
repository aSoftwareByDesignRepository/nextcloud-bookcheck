<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\CalibreLibraryScanner;
use PHPUnit\Framework\TestCase;

/**
 * FM-03 / AC-03-6/8: read-only Calibre library inventory.
 */
final class CalibreLibraryScannerTest extends TestCase
{
	private CalibreLibraryScanner $s;
	private string $root;

	protected function setUp(): void
	{
		$this->s = new CalibreLibraryScanner();
		$this->root = sys_get_temp_dir() . '/bkc-calibre-' . bin2hex(random_bytes(5));
		mkdir($this->root, 0777, true);
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->root)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($it as $item) {
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}
		rmdir($this->root);
	}

	private function touch(string $relative): void
	{
		$path = $this->root . '/' . $relative;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		file_put_contents($path, 'x');
	}

	private function treeChecksum(): string
	{
		$files = [];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $item) {
			$files[] = substr($item->getPathname(), strlen($this->root)) . ':' . ($item->isFile() ? filesize($item->getPathname()) : 'dir');
		}
		sort($files);
		return hash('sha256', implode('|', $files));
	}

	public function testInventoryOfMixedCalibreLibrary(): void
	{
		$this->touch('metadata.db');
		$this->touch('Author A/Book One (1)/metadata.opf');
		$this->touch('Author A/Book One (1)/cover.jpg');
		$this->touch('Author A/Book One (1)/Book One - Author A.pdf');
		$this->touch('Author A/Book One (1)/Book One - Author A.epub');
		$this->touch('Author A/Book Two (2)/Book Two - Author A.mobi');
		$this->touch('Author B/Only Word Doc (3)/book.docx');
		mkdir($this->root . '/Empty Author', 0777, true);

		$result = $this->s->scan($this->root);
		self::assertSame(2, $result['total']);
		$byFolder = [];
		foreach ($result['books'] as $book) {
			$byFolder[$book['folder']] = $book;
		}
		self::assertArrayHasKey('Author A/Book One (1)', $byFolder);
		self::assertSame(1, $byFolder['Author A/Book One (1)']['calibreId']);
		self::assertSame('metadata.opf', $byFolder['Author A/Book One (1)']['opf']);
		self::assertSame('cover.jpg', $byFolder['Author A/Book One (1)']['cover']);
		self::assertSame(['Book One - Author A.epub', 'Book One - Author A.pdf'], $byFolder['Author A/Book One (1)']['formats']);
		self::assertSame(2, $byFolder['Author A/Book Two (2)']['calibreId']);
		self::assertNull($byFolder['Author A/Book Two (2)']['opf']);

		$skippedFolders = array_column($result['skipped'], 'folder');
		self::assertContains('Author B/Only Word Doc (3)', $skippedFolders);
	}

	public function testScanIsReadOnly(): void
	{
		$this->touch('Author A/Book (1)/metadata.opf');
		$this->touch('Author A/Book (1)/book.epub');
		$before = $this->treeChecksum();
		$this->s->scan($this->root);
		self::assertSame($before, $this->treeChecksum(), 'the Calibre library is never modified');
	}

	public function testBookWithOpfButNoSupportedFormatIsSkipped(): void
	{
		$this->touch('Author/Book (9)/metadata.opf');
		$this->touch('Author/Book (9)/book.azw4');
		$result = $this->s->scan($this->root);
		self::assertSame(0, $result['total']);
		self::assertSame('no_supported_format', $result['skipped'][0]['reason']);
	}

	public function testMaxBooksBound(): void
	{
		for ($i = 1; $i <= 5; $i++) {
			$this->touch("Author/Book $i ($i)/book.epub");
		}
		$result = $this->s->scan($this->root, 3);
		self::assertSame(3, $result['total']);
	}

	public function testInvalidPathThrows(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->s->scan($this->root . '/does-not-exist');
	}

	public function testCalibreIdParsing(): void
	{
		self::assertSame(42, $this->s->calibreIdFromFolder('Dune (42)'));
		self::assertNull($this->s->calibreIdFromFolder('Dune'));
		self::assertNull($this->s->calibreIdFromFolder('Dune (Deluxe)'));
	}
}
