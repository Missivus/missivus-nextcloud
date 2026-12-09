<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace OCA\Missivus\Adapter;

use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Solvetus\Missivus\Contract\HttpClientInterface;
use Solvetus\Missivus\Contract\HttpResponse;

/**
 * Adapts Nextcloud's IClientService to the transport's two-method contract:
 * an HTTP error status is a normal HttpResponse, and only a request that could
 * not be made at all throws. Going through IClientService keeps Nextcloud's
 * proxy and CA-bundle configuration in effect.
 *
 * It never follows a redirect. Nextcloud's client (Guzzle with its default
 * RedirectMiddleware) would otherwise repeat a 307 or 308 with method and body
 * to whatever host the Location names, so a redirected token request would
 * carry the client secret there. A 3xx answer is a failure that names the host
 * and the status, never the Location.
 */
class HttpClient implements HttpClientInterface {
	public function __construct(
		private IClientService $clientService,
	) {
	}

	#[\Override]
	public function post($url, $body, array $headers = [], $timeout = 30): HttpResponse {
		return $this->request('post', (string)$url, (string)$body, $headers, (int)$timeout);
	}

	#[\Override]
	public function put($url, $body, array $headers = [], $timeout = 60): HttpResponse {
		return $this->request('put', (string)$url, (string)$body, $headers, (int)$timeout);
	}

	private function request(string $method, string $url, string $body, array $headers, int $timeout): HttpResponse {
		$client = $this->clientService->newClient();
		try {
			/** @var IResponse $response */
			$response = $client->$method($url, [
				'body' => $body,
				'headers' => $headers,
				'timeout' => $timeout,
				// Graph error statuses carry the diagnostic body; they must come
				// back as responses, not exceptions.
				'http_errors' => false,
				// Nextcloud passes false through to Guzzle untouched (its
				// redirect host check only wraps an array value).
				'allow_redirects' => false,
			]);
		} catch (\Throwable $e) {
			// Belt and braces for stacks where http_errors is not honoured:
			// an HTTP-status exception still carries the response we want.
			if ($e instanceof \GuzzleHttp\Exception\BadResponseException) {
				$response = $e->getResponse();
				return new HttpResponse($response->getStatusCode(), (string)$response->getBody(), []);
			}
			throw new \RuntimeException('Missivus: HTTP request failed: ' . $e->getMessage(), 0, $e);
		}
		$status = $response->getStatusCode();
		if ($status >= 300 && $status < 400) {
			throw new \RuntimeException(self::redirectRefused($url, $status));
		}
		return new HttpResponse(
			$status,
			(string)$response->getBody(),
			$this->flattenHeaders($response),
		);
	}

	/**
	 * Names the host the request went to and the status, and nothing of the
	 * Location: a redirect target is somebody else's URL.
	 */
	private static function redirectRefused(string $url, int $status): string {
		$host = parse_url($url, PHP_URL_HOST);
		return (is_string($host) && $host !== '' ? $host : 'The endpoint') . ' answered with a redirect (HTTP ' . $status
			. '). Missivus never follows redirects, so nothing was sent to the address it named.';
	}

	/** @return array<string, string> */
	private function flattenHeaders(IResponse $response): array {
		$flat = [];
		foreach ($response->getHeaders() as $name => $values) {
			$flat[(string)$name] = implode(', ', (array)$values);
		}
		return $flat;
	}
}
