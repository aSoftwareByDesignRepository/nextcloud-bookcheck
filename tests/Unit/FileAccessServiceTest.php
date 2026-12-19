<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Service\FileAccessService;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

final class FileAccessServiceTest extends TestCase {
	private function makeService(?IRootFolder $root = null): FileAccessService {
		$root = $root ?? $this->createMock(IRootFolder::class);
		$enc = $this->createMock(IEncryptionManager::class);
		$enc->method('isEnabled')->willReturn(false);
		return new FileAccessService($root, $enc);
	}

	public function testResolveReadableFileRejectsEmptyUser(): void {
		$this->expectException(NotFoundException::class);
		$this->makeService()->resolveReadableFile('', 1);
	}

	public function testResolveReadableFileRejectsNonPositiveId(): void {
		$this->expectException(NotFoundException::class);
		$this->makeService()->resolveReadableFile('alice', 0);
	}

	public function testResolveReadableFileRejectsMissingNode(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->with(123)->willReturn([]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->makeService($root)->resolveReadableFile('alice', 123);
	}

	public function testResolveReadableFileRejectsUnreadableFile(): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(false);
		$file->method('getMimeType')->willReturn('application/pdf');
		$file->method('getName')->willReturn('book.pdf');
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->makeService($root)->resolveReadableFile('alice', 10);
	}

	public function testResolveReadableFileRejectsDisallowedMime(): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getMimeType')->willReturn('application/x-msdos-program');
		$file->method('getName')->willReturn('evil.exe');
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->makeService($root)->resolveReadableFile('alice', 10);
	}

	public function testResolveReadableFileAcceptsPdfForOwner(): void {
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getMimeType')->willReturn('application/pdf');
		$file->method('getName')->willReturn('book.pdf');
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		$resolved = $this->makeService($root)->resolveReadableFile('alice', 10);
		$this->assertSame($file, $resolved);
	}

	public function testNormalizeFormatRecognizesKepub(): void {
		$svc = $this->makeService();
		$this->assertSame('kepub', $svc->normalizeFormat('book.kepub.epub', 'application/epub+zip'));
		$this->assertSame('pdf', $svc->normalizeFormat('book.PDF', 'application/pdf'));
		$this->assertSame('cbz', $svc->normalizeFormat('comic.cbz', 'application/zip'));
	}

	public function testIsAllowedBookFileRejectsUnknownExtension(): void {
		$svc = $this->makeService();
		$this->assertFalse($svc->isAllowedBookFile('application/octet-stream', 'malware.exe'));
		$this->assertTrue($svc->isAllowedBookFile('application/epub+zip', 'book.epub'));
	}

	public function testResolveWritableFolderAcceptsUpdateableFolder(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('isUpdateable')->willReturn(true);
		$user = $this->createMock(Folder::class);
		$user->method('getById')->with(10)->willReturn([$folder]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($user);

		$this->assertSame($folder, $this->makeService($root)->resolveWritableFolder('alice', 10));
	}

	public function testResolveWritableFolderRejectsReadOnlyFolderAsNotFound(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('isUpdateable')->willReturn(false);
		$user = $this->createMock(Folder::class);
		$user->method('getById')->with(10)->willReturn([$folder]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($user);

		$this->expectException(NotFoundException::class);
		$this->makeService($root)->resolveWritableFolder('alice', 10);
	}

	public function testResolveWritableFolderRejectsForeignAndInvalidIds(): void {
		$user = $this->createMock(Folder::class);
		$user->method('getById')->willReturn([]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($user);
		$svc = $this->makeService($root);
		foreach ([0, -1] as $id) {
			try {
				$svc->resolveWritableFolder('alice', $id);
				$this->fail('expected NotFound for id ' . $id);
			} catch (NotFoundException) {
				$this->addToAssertionCount(1);
			}
		}
		$this->expectException(NotFoundException::class);
		$svc->resolveWritableFolder('', 5);
	}
}
