<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

/**
 * Shared chapter HTML sanitizer for every reflowable reader (EPUB, FB2, MOBI).
 *
 * Builds the sandboxed chapter document: drops every executable or externally
 * fetchable element/attribute, inlines only images approved by the caller's
 * resolver, and applies the reader theme. The output is intended for an
 * iframe with `sandbox=""` and a `default-src 'none'` CSP meta tag.
 */
class ChapterSanitizer
{
	public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
	public const MAX_CHAPTER_IMAGES_BYTES = 10 * 1024 * 1024;

	/** @var list<string> */
	private const DROP_ELEMENTS = [
		'script', 'style', 'link', 'iframe', 'object', 'embed', 'form', 'input', 'button',
		'textarea', 'select', 'option', 'video', 'audio', 'source', 'track', 'canvas',
		'map', 'area', 'meta', 'base', 'applet', 'frame', 'frameset', 'svg', 'math',
	];

	/**
	 * @param string $xhtml book-provided markup
	 * @param callable(string):?array{bytes:string,mime:string} $resolveImage
	 *        receives the raw `src` value of an `<img>`; return capped bytes +
	 *        mime type to inline it, or null to drop the image
	 */
	public function sanitize(
		string $xhtml,
		callable $resolveImage,
		string $theme = 'light',
		int $fontSize = 18,
		float $lineHeight = 1.6,
		string $fontFamily = 'serif',
		bool $justify = false,
	): string {
		$doc = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$loaded = $doc->loadXML($xhtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			if (!$loaded) {
				$loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $xhtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			}
			if (!$loaded) {
				return '<p>This chapter could not be displayed.</p>';
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		$imageBudget = self::MAX_CHAPTER_IMAGES_BYTES;

		$xpath = new \DOMXPath($doc);
		foreach (self::DROP_ELEMENTS as $tag) {
			foreach ($xpath->query('//*[local-name()="' . $tag . '"]') ?: [] as $node) {
				$node->parentNode?->removeChild($node);
			}
		}
		// Attributes: drop handlers, style/url refs, and any external reference.
		foreach ($xpath->query('//*') ?: [] as $element) {
			if (!$element instanceof \DOMElement) {
				continue;
			}
			$remove = [];
			foreach ($element->attributes as $attribute) {
				$name = strtolower($attribute->nodeName);
				$value = trim((string)$attribute->nodeValue);
				if (str_starts_with($name, 'on') || $name === 'style' || $name === 'srcdoc' || $name === 'formaction') {
					$remove[] = $attribute->nodeName;
					continue;
				}
				if (in_array($name, ['src', 'href', 'xlink:href', 'poster', 'data', 'action'], true)) {
					if ($element->localName === 'img' && $name === 'src') {
						continue; // handled below
					}
					$remove[] = $attribute->nodeName;
				}
			}
			foreach ($remove as $name) {
				$element->removeAttribute($name);
			}
		}
		// Images: only resolver-approved, inlined, capped.
		foreach ($xpath->query('//*[local-name()="img"]') ?: [] as $img) {
			if (!$img instanceof \DOMElement) {
				continue;
			}
			$src = trim((string)$img->getAttribute('src'));
			$image = $src !== '' ? $resolveImage($src) : null;
			$inline = null;
			if (is_array($image) && isset($image['bytes'], $image['mime'])
				&& strlen($image['bytes']) <= self::MAX_IMAGE_BYTES
				&& strlen($image['bytes']) <= $imageBudget
				&& str_starts_with((string)$image['mime'], 'image/')) {
				$imageBudget -= strlen($image['bytes']);
				$inline = 'data:' . $image['mime'] . ';base64,' . base64_encode($image['bytes']);
			}
			if ($inline !== null) {
				$img->setAttribute('src', $inline);
				$img->removeAttribute('srcset');
				$img->setAttribute('alt', $img->getAttribute('alt'));
			} else {
				$img->parentNode?->removeChild($img);
			}
		}
		// Any remaining element that still carries an absolute URL loses it.
		foreach ($xpath->query('//@*') ?: [] as $attribute) {
			if ($attribute instanceof \DOMAttr && preg_match('#^(?:https?:)?//#i', trim((string)$attribute->nodeValue)) === 1) {
				$attribute->ownerElement?->removeAttribute($attribute->nodeName);
			}
		}

		$body = $doc->getElementsByTagName('body')->item(0);
		$content = '';
		if ($body instanceof \DOMElement) {
			foreach ($body->childNodes as $child) {
				$content .= $doc->saveXML($child) ?: '';
			}
		} else {
			$content = $doc->saveXML() ?: '';
		}

		$palette = match (strtolower($theme)) {
			'sepia' => ['#f4ecd8', '#3b2f1f'],
			'dark' => ['#16181c', '#e6e6e6'],
			default => ['#ffffff', '#1b1b1b'],
		};
		$fontSize = max(14, min(28, $fontSize));
		$lineHeight = max(1.2, min(2.0, $lineHeight));
		$family = match ($fontFamily) { 'sans' => 'system-ui, -apple-system, "Segoe UI", sans-serif', 'dyslexic' => '"OpenDyslexic", Verdana, sans-serif', default => 'Georgia, "Times New Roman", serif' };
		$align = $justify ? 'justify' : 'left';
		$css = '<style>'
			. 'html,body{margin:0;padding:0;background:' . $palette[0] . ';}'
			. 'body{font-family:' . $family . ';font-size:' . $fontSize . 'px;line-height:' . $lineHeight . ';text-align:' . $align . ';color:' . $palette[1] . ';padding:1rem 1.25rem 4rem;max-width:46rem;margin:0 auto;overflow-wrap:break-word;background:' . $palette[0] . ';}'
			. 'img{max-width:100%;height:auto;}'
			. 'h1,h2,h3,h4{line-height:1.25;margin:1.4em 0 .5em;}'
			. 'p{margin:0 0 .9em;}'
			. 'blockquote{border-left:3px solid currentColor;margin:0 0 1em;padding-left:1em;opacity:.85;}'
			. 'pre,code{font-family:monospace;white-space:pre-wrap;}'
			. 'table{max-width:100%;border-collapse:collapse;} td,th{padding:.2em .4em;}'
			. 'a{color:inherit;text-decoration:underline;}'
			. '.fb2-title{font-size:1.35em;}'
			. '.fb2-subtitle{font-size:1.1em;font-style:italic;}'
			. '.fb2-v{margin:0 0 .3em;}'
			. '.fb2-text-author{text-align:right;}'
			. '.fb2-empty-line{height:.8em;margin:0;}'
			. '</style>';
		$csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'; font-src \'none\'; script-src \'none\'; connect-src \'none\'; media-src \'none\'; object-src \'none\'; form-action \'none\'; base-uri \'none\'">';

		return '<!DOCTYPE html><html><head><meta charset="utf-8">' . $csp . $css . '</head><body>' . $content . '</body></html>';
	}
}
