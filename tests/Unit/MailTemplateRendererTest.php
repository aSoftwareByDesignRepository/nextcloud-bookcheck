<?php

declare(strict_types=1);

namespace OCA\BookCheck\Tests\Unit;

use OCA\BookCheck\Util\MailTemplateRenderer;
use PHPUnit\Framework\TestCase;

/** FM-15 / AC-15-6: variables resolve, unknown/missing go blank, headers can't be injected. */
final class MailTemplateRendererTest extends TestCase
{
	public function testKnownVariablesResolve(): void
	{
		$out = MailTemplateRenderer::render('{{title}} by {{authors}} ({{ series }})', [
			'title' => 'Dune',
			'authors' => ['Frank Herbert'],
			'series' => 'Dune Chronicles',
		]);
		self::assertSame('Dune by Frank Herbert (Dune Chronicles)', $out);
	}

	public function testMissingAndUnknownVariablesRenderBlank(): void
	{
		self::assertSame(' - ', MailTemplateRenderer::render('{{missing}} - {{not_a_var}}', []));
	}

	public function testHeaderInjectionIsStrippedFromSubjects(): void
	{
		$subject = MailTemplateRenderer::subject("Your book: {{title}}", ['title' => "Evil\r\nBcc: victim@example.test"]);
		self::assertStringNotContainsString("\r", $subject);
		self::assertStringNotContainsString("\n", $subject);
		self::assertStringContainsString('Evil Bcc: victim@example.test', $subject);
	}

	public function testSubjectsAndBodiesAreBounded(): void
	{
		self::assertLessThanOrEqual(200, mb_strlen(MailTemplateRenderer::subject(str_repeat('x', 500), [])));
		self::assertLessThanOrEqual(20000, mb_strlen(MailTemplateRenderer::body(str_repeat('x', 30000), [])));
	}

	public function testLexiconIsDocumented(): void
	{
		self::assertContains('title', MailTemplateRenderer::VARIABLES);
		self::assertContains('appUrl', MailTemplateRenderer::VARIABLES);
	}
}
