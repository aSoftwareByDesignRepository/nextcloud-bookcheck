<?php

declare(strict_types=1);

namespace OCA\BookCheck\Util;

/**
 * FM-03 / AC-03-6/9/10 / NN-16: parse one Calibre `metadata.opf` sidecar.
 *
 * Read-only and pure: returns a normalized metadata record, never writes.
 * Custom/composite columns are NOT guessed into first-class fields; they are
 * reported as `skippedColumns`. Ratings use Calibre's 0–10 scale and are
 * documented-converted to BookCheck's 1–5 stars.
 */
final class CalibreOpfParser
{
	public const MAX_OPF_BYTES = 8 * 1024 * 1024;
	public const MAX_AUTHORS = 32;
	public const MAX_TAGS = 128;

	/**
	 * @return array{
	 *   title:?string,titleSort:?string,authors:list<string>,authorSort:?string,
	 *   series:?string,seriesIndex:?float,tags:list<string>,publisher:?string,
	 *   publishedAt:?string,languages:list<string>,rating:?int,description:?string,
	 *   identifiers:list<array{type:string,value:string,provenance:string}>,
	 *   coverHref:?string,uuid:?string,timestamp:?string,skippedColumns:list<string>
	 * }
	 * @throws \InvalidArgumentException when the OPF is unreadable or malformed
	 */
	public function parse(string $opfXml): array
	{
		if (strlen($opfXml) > self::MAX_OPF_BYTES) {
			throw new \InvalidArgumentException('opf_too_large');
		}
		$previous = libxml_use_internal_errors(true);
		try {
			$doc = new \DOMDocument();
			if (!$doc->loadXML($opfXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
				throw new \InvalidArgumentException('opf_invalid');
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		$xpath = new \DOMXPath($doc);
		$xpath->registerNamespace('opf', 'http://www.idpf.org/2007/opf');
		$xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
		$xpath->registerNamespace('calibre', 'http://calibre.kovidgoyal.net/2009/metadata');

		$result = [
			'title' => $this->firstText($xpath, '//dc:title'),
			'titleSort' => null,
			'authors' => [],
			'authorSort' => null,
			'series' => null,
			'seriesIndex' => null,
			'tags' => [],
			'publisher' => $this->firstText($xpath, '//dc:publisher'),
			'publishedAt' => $this->firstText($xpath, '//dc:date'),
			'languages' => [],
			'rating' => null,
			'description' => null,
			'identifiers' => [],
			'coverHref' => null,
			'uuid' => null,
			'timestamp' => null,
			'skippedColumns' => [],
		];

		foreach ($xpath->query('//dc:creator') ?: [] as $creator) {
			if (count($result['authors']) >= self::MAX_AUTHORS) {
				break;
			}
			$name = $this->clean((string)$creator->textContent);
			if ($name !== '' && !in_array($name, $result['authors'], true)) {
				$result['authors'][] = $name;
			}
			$sort = $creator instanceof \DOMElement ? $creator->getAttributeNS('http://www.idpf.org/2007/opf', 'file-as') : '';
			if ($sort !== '' && $result['authorSort'] === null) {
				$result['authorSort'] = $this->clean($sort);
			}
		}

		foreach ($xpath->query('//dc:subject') ?: [] as $subject) {
			if (count($result['tags']) >= self::MAX_TAGS) {
				break;
			}
			$tag = $this->clean((string)$subject->textContent);
			if ($tag !== '' && !in_array($tag, $result['tags'], true)) {
				$result['tags'][] = $tag;
			}
		}

		foreach ($xpath->query('//dc:language') ?: [] as $language) {
			$value = $this->clean((string)$language->textContent);
			if ($value !== '') {
				$result['languages'][] = $value;
			}
		}

		$description = $this->firstText($xpath, '//dc:description');
		$result['description'] = $description !== null ? $this->plainText($description) : null;

		foreach ($xpath->query('//dc:identifier') ?: [] as $identifier) {
			$value = $this->clean((string)$identifier->textContent);
			if ($value === '') {
				continue;
			}
			$scheme = $identifier instanceof \DOMElement ? strtolower($identifier->getAttributeNS('http://www.idpf.org/2007/opf', 'scheme')) : '';
			if ($scheme === 'uuid' || str_starts_with(strtolower($value), 'urn:uuid:')) {
				$result['uuid'] = preg_replace('/^urn:uuid:/i', '', $value) ?? $value;
				continue;
			}
			if ($scheme === '' && str_starts_with(strtolower($value), 'urn:isbn:')) {
				$scheme = 'isbn';
			}
			if ($scheme === 'isbn' || str_starts_with(strtolower($value), 'urn:isbn:')) {
				$result['identifiers'][] = ['type' => 'isbn', 'value' => preg_replace('/^urn:isbn:/i', '', $value) ?? $value, 'provenance' => 'calibre-opf'];
			} elseif ($scheme === 'asin' || $scheme === 'amazon') {
				$result['identifiers'][] = ['type' => 'asin', 'value' => $value, 'provenance' => 'calibre-opf'];
			} elseif ($scheme !== '') {
				$result['identifiers'][] = ['type' => $scheme, 'value' => $value, 'provenance' => 'calibre-opf'];
			}
		}

		$coverId = null;
		foreach ($xpath->query('//opf:meta') ?: [] as $meta) {
			if (!$meta instanceof \DOMElement) {
				continue;
			}
			$name = strtolower($meta->getAttribute('name'));
			$content = $meta->getAttribute('content');
			switch ($name) {
				case 'calibre:series':
					$result['series'] = $this->clean($content);
					break;
				case 'calibre:series_index':
					$result['seriesIndex'] = is_numeric($content) ? (float)$content : null;
					break;
				case 'calibre:title_sort':
					$result['titleSort'] = $this->clean($content);
					break;
				case 'calibre:timestamp':
					$result['timestamp'] = $this->clean($content);
					break;
				case 'calibre:rating':
					// Calibre stores 0–10; BookCheck uses 1–5 stars.
					if (is_numeric($content) && (int)$content > 0) {
						$result['rating'] = max(1, min(5, (int)round((int)$content / 2)));
					}
					break;
				case 'cover':
					$coverId = trim($content);
					break;
				default:
					if (str_starts_with($name, 'calibre:')) {
						$result['skippedColumns'][] = $name;
					}
			}
		}

		if ($coverId !== null && $coverId !== '') {
			foreach ($xpath->query('//opf:manifest/opf:item') ?: [] as $item) {
				if ($item instanceof \DOMElement && $item->getAttribute('id') === $coverId) {
					$result['coverHref'] = $this->clean($item->getAttribute('href'));
					break;
				}
			}
		}

		$result['skippedColumns'] = array_values(array_unique($result['skippedColumns']));
		return $result;
	}

	private function firstText(\DOMXPath $xpath, string $query): ?string
	{
		$nodes = $xpath->query($query);
		if ($nodes === false || $nodes->length === 0) {
			return null;
		}
		$value = $this->clean((string)$nodes->item(0)?->textContent);
		return $value !== '' ? $value : null;
	}

	private function clean(string $value): string
	{
		$value = str_replace(["\r", "\n", "\t", "\0"], ' ', $value);
		$value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
		return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
	}

	private function plainText(string $value): string
	{
		$text = preg_replace('/<br\s*\/?>/i', "\n", $value) ?? $value;
		$text = preg_replace('/<\/p>/i', "\n\n", $text) ?? $text;
		$text = strip_tags($text);
		return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
}
