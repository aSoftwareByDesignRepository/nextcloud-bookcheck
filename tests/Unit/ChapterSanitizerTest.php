<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Service\ChapterSanitizer;
use PHPUnit\Framework\TestCase;

final class ChapterSanitizerTest extends TestCase
{
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	public function testDropsExecutableAndExternalContent(): void
	{
		$html = '<html><body><p onclick="steal()">Hello</p>'
			. '<script>alert(1)</script><style>body{display:none}</style>'
			. '<iframe src="https://evil.example"></iframe>'
			. '<a href="https://evil.example/go">go</a>'
			. '<img src="https://evil.example/pixel.png"/></body></html>';
		$out = (new ChapterSanitizer())->sanitize($html, static fn(string $src): ?array => null);
		$this->assertStringNotContainsString('<script', $out);
		$this->assertStringNotContainsString('<iframe', $out);
		$this->assertStringNotContainsString('onclick', $out);
		$this->assertStringNotContainsString('evil.example', $out);
		$this->assertStringContainsString('Hello', $out);
		$this->assertStringContainsString("default-src 'none'", $out);
	}

	public function testInlinesOnlyResolverApprovedImages(): void
	{
		$html = '<html><body><img src="ok"/><img src="unknown"/><img src="huge"/></body></html>';
		$png = base64_decode(self::PNG, true);
		$this->assertIsString($png);
		$huge = str_repeat('x', ChapterSanitizer::MAX_IMAGE_BYTES + 1);
		$resolver = static function (string $src) use ($png, $huge): ?array {
			return match ($src) {
				'ok' => ['bytes' => $png, 'mime' => 'image/png'],
				'huge' => ['bytes' => $huge, 'mime' => 'image/png'],
				default => null,
			};
		};
		$out = (new ChapterSanitizer())->sanitize($html, $resolver);
		$this->assertSame(1, substr_count($out, '<img'));
		$this->assertStringContainsString('data:image/png;base64,', $out);
	}

	public function testNonImageMimeIsNeverInlined(): void
	{
		$html = '<html><body><img src="x"/></body></html>';
		$out = (new ChapterSanitizer())->sanitize($html, static fn(string $src): ?array => ['bytes' => '<svg onload="alert(1)"/>', 'mime' => 'text/html']);
		$this->assertStringNotContainsString('<img', $out);
		$this->assertStringNotContainsString('onload', $out);
	}

	public function testThemeAndFontClamping(): void
	{
		$out = (new ChapterSanitizer())->sanitize('<html><body><p>x</p></body></html>', static fn(string $src): ?array => null, 'dark', 999, 9.9);
		$this->assertStringContainsString('#16181c', $out);
		$this->assertStringContainsString('font-size:28px', $out);
		$this->assertStringContainsString('line-height:2', $out);
	}

	public function testMalformedMarkupStillYieldsASandboxedDocument(): void
	{
		$out = (new ChapterSanitizer())->sanitize('<p>broken <b>markup', static fn(string $src): ?array => null);
		$this->assertStringContainsString('<!DOCTYPE html>', $out);
		$this->assertStringContainsString('broken', $out);
		$this->assertStringContainsString("script-src 'none'", $out);
	}

	public function testTotalImageBudgetIsEnforced(): void
	{
		$oneMb = str_repeat('x', 1024 * 1024);
		$html = '<html><body>' . str_repeat('<img src="same"/>', 11) . '</body></html>';
		$out = (new ChapterSanitizer())->sanitize($html, static fn(string $src): ?array => ['bytes' => $oneMb, 'mime' => 'image/png']);
		// 10 MB budget / 1 MB per image = 10 inlined, the eleventh is dropped.
		$this->assertSame(10, substr_count($out, '<img'));
	}
}
