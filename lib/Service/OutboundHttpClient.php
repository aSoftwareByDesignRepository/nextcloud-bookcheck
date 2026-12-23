<?php

declare(strict_types=1);

namespace OCA\BookCheck\Service;

use OCA\BookCheck\Exception\ValidationException;
use OCP\Http\Client\IClientService;

/**
 * INV-4: the single egress for provider HTTP.
 *
 * Nextcloud's client service already pins DNS and rejects local/metadata
 * addresses (SSRF + rebinding). On top of that this wrapper enforces an exact
 * host allowlist, https, no credentials in the URL, no redirects, bounded
 * timeouts and a response size cap. Callers never log headers or bodies.
 */
class OutboundHttpClient
{
	public const CONNECT_TIMEOUT = 10;
	public const TIMEOUT = 30;
	public const MAX_BODY_BYTES = 5_000_000;

	public function __construct(private IClientService $clientService)
	{
	}

	/**
	 * @param list<string> $allowedHosts exact host names, no wildcards
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string,headers:array<string,mixed>}
	 */
	public function request(
		string $method,
		string $url,
		array $allowedHosts,
		array $headers = [],
		?string $body = null,
		int $maxBytes = self::MAX_BODY_BYTES,
		bool $allowHttpLocal = false,
	): array {
		$parts = parse_url($url);
		$scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
		$hostLower = is_array($parts) ? strtolower((string)($parts['host'] ?? '')) : '';
		$localHttp = $allowHttpLocal && $scheme === 'http' && in_array($hostLower, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
		if (!is_array($parts) || !isset($parts['host']) || ($scheme !== 'https' && !$localHttp)) {
			throw new ValidationException('Only https provider URLs are allowed.', ['url' => 'invalid']);
		}
		if (isset($parts['user']) || isset($parts['pass'])) {
			throw new ValidationException('Provider URLs must not contain credentials.', ['url' => 'invalid']);
		}
		$host = strtolower((string)$parts['host']);
		$allowed = array_map(static fn(string $h): string => strtolower(trim($h)), $allowedHosts);
		if (!in_array($host, $allowed, true)) {
			throw new ValidationException('That provider host is not allowed.', ['url' => 'host_not_allowed']);
		}

		$options = [
			'headers' => $headers,
			'timeout' => self::TIMEOUT,
			'connect_timeout' => self::CONNECT_TIMEOUT,
			'allow_redirects' => false,
			'verify' => true,
			'http_errors' => false,
		];
		if ($body !== null) {
			$options['body'] = $body;
		}
		$client = $this->clientService->newClient();
		$response = match (strtoupper($method)) {
			'GET' => $client->get($url, $options),
			'POST' => $client->post($url, $options),
			'PUT' => $client->put($url, $options),
			default => throw new ValidationException('Unsupported provider method.', ['method' => 'invalid']),
		};
		$raw = $response->getBody();
		$content = is_resource($raw) ? (string)stream_get_contents($raw, $maxBytes + 1) : substr((string)$raw, 0, $maxBytes + 1);
		if (strlen($content) > $maxBytes) {
			throw new \RuntimeException('provider_response_too_large');
		}
		return [
			'status' => $response->getStatusCode(),
			'body' => $content,
			'headers' => $response->getHeaders(),
		];
	}
}
