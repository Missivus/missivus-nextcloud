<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace OCA\Missivus\Tests\Unit;

use OCA\Missivus\Adapter\HttpClient;
use OCA\Missivus\Adapter\Logger;
use OCA\Missivus\Adapter\TokenCache;
use OCA\Missivus\Mail\GraphMailer;
use OCA\Missivus\Mail\MessageConverter;
use OCA\Missivus\Tests\Support\MissivusTestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/**
 * The redirect gate, unit level: no redirect is ever followed.
 *
 * The client below behaves like the one Nextcloud 33 and 34 hand out (Guzzle 7.17 with its default
 * RedirectMiddleware): unless a request says allow_redirects => false, a 3xx with a Location is
 * followed, and a 307 or 308 repeats the method and the body. Host A plays Microsoft and answers one
 * step of a send with a redirect to host B. Host B is a working Microsoft, so anything that reached
 * it would have gone through: a repeated token request carries the client secret. The assertion
 * that matters is that host B saw nothing.
 *
 * tests/Integration/redirect-gate.sh runs the same matrix against the real Nextcloud client.
 */
class RedirectGateTest extends MissivusTestCase {
	private const HOST_A = 'https://a.missivus.test';
	private const HOST_B = 'https://b.missivus.test';
	private const REDIRECTS = [301, 302, 303, 307, 308];
	private const SMALL_STEPS = ['token', 'send'];
	private const LARGE_STEPS = ['draft', 'session', 'upload', 'draft-send'];

	/** @var list<array{host: string, step: string, method: string, body: string, headers: array}> */
	private array $journal = [];

	public function testTheAdapterAsksForNoRedirects(): void {
		$this->queueResponse(200, 'ok');
		(new HttpClient($this->clientService()))->post('https://graph.microsoft.com/v1.0/x', '{}');
		$this->assertArrayHasKey('allow_redirects', $this->httpRequests[0]['options']);
		$this->assertFalse($this->httpRequests[0]['options']['allow_redirects']);
	}

	public function testTheRedirectTargetIsReachable(): void {
		// Without this, an empty journal for host B could mean the fake never follows anything.
		$client = $this->followingClient('token', 307, followAlways: true);
		$client->post(self::HOST_A . '/tenant/oauth2/v2.0/token', ['body' => 'client_secret=x']);
		$this->assertSame(['a', 'b'], array_column($this->journal, 'host'));
	}

	public function testNoRedirectIsFollowedOnAnyStep(): void {
		$problems = [];
		foreach (self::REDIRECTS as $status) {
			foreach (array_merge(self::SMALL_STEPS, self::LARGE_STEPS) as $step) {
				$label = "$status at $step";
				$this->journal = [];
				$this->logLines = [];
				$this->appConfigValues = [];
				$this->cacheValues = [];
				$this->configure();
				$this->systemValues['missivus'] = [
					'login_base_url' => self::HOST_A,
					'graph_base_url' => self::HOST_A,
				];
				$mailer = $this->mailerWith($this->followingService($step, $status));
				$message = $this->makeMessage();
				$message->setTo(['someone@example.org']);
				$message->setSubject('Gate');
				if (in_array($step, self::LARGE_STEPS, true)) {
					$message->getSymfonyEmail()->attach(str_repeat('A', 3500000), 'big.bin', 'application/octet-stream');
				}

				$failure = '';
				try {
					$mailer->sendWithoutFallback($message);
					$problems[] = "$label: the send succeeded";
				} catch (\Throwable $e) {
					$failure = $e->getMessage();
				}

				$reachedB = array_values(array_filter($this->journal, static fn (array $r): bool => $r['host'] === 'b'));
				if ($reachedB !== []) {
					$problems[] = "$label: host B was contacted: " . json_encode(array_map(
						static fn (array $r): string => $r['method'] . ' ' . $r['step'] . (str_contains($r['body'], 'hunter2-correct-horse-battery') ? ' WITH THE CLIENT SECRET' : ''),
						$reachedB
					));
				}
				$stepsOnA = array_column($this->journal, 'step');
				if (!in_array($step, $stepsOnA, true)) {
					$problems[] = "$label: the redirecting step was never reached (" . implode(', ', $stepsOnA) . ')';
				}
				foreach (['b.missivus.test', 'hunter2-correct-horse-battery', '/elsewhere'] as $needle) {
					if (str_contains($failure, $needle)) {
						$problems[] = "$label: the failure names $needle: $failure";
					}
				}
			}
		}
		$this->assertSame([], $problems, implode("\n", $problems));
	}

	private function mailerWith(IClientService $service): GraphMailer {
		return new GraphMailer(
			$this->innerMailer(),
			$this->configService(),
			new MessageConverter(),
			new HttpClient($service),
			new TokenCache($this->cacheFactory()),
			new Logger($this->psrLogger()),
			$this->dispatcher(),
			$this->l10n(),
		);
	}

	private function followingService(string $redirectStep, int $status): IClientService {
		$service = $this->createStub(IClientService::class);
		$service->method('newClient')->willReturn($this->followingClient($redirectStep, $status));
		return $service;
	}

	private function followingClient(string $redirectStep, int $status, bool $followAlways = false): IClient {
		$client = $this->createStub(IClient::class);
		$client->method('post')->willReturnCallback(
			fn (string $url, array $options = []) => $this->exchange('post', $url, $options, $redirectStep, $status, $followAlways, 0)
		);
		$client->method('put')->willReturnCallback(
			fn (string $url, array $options = []) => $this->exchange('put', $url, $options, $redirectStep, $status, $followAlways, 0)
		);
		return $client;
	}

	private function exchange(string $method, string $url, array $options, string $redirectStep, int $status, bool $followAlways, int $depth): IResponse {
		$host = str_starts_with($url, self::HOST_B) ? 'b' : 'a';
		$step = self::stepOf($method, $url);
		$this->journal[] = [
			'host' => $host,
			'step' => $step,
			'method' => $method,
			'body' => (string)($options['body'] ?? ''),
			'headers' => (array)($options['headers'] ?? []),
		];

		if ($host === 'a' && $step === $redirectStep) {
			$location = self::HOST_B . '/elsewhere' . (string)parse_url($url, PHP_URL_PATH);
			$follows = $followAlways || !array_key_exists('allow_redirects', $options) || $options['allow_redirects'] !== false;
			if ($follows && $depth < 5) {
				// Guzzle's RedirectMiddleware: 307/308 keep method and body; 301/302 (non-strict)
				// and 303 turn into a bodiless GET. Authorization is dropped across origins.
				$keep = in_array($status, [307, 308], true);
				$next = $options;
				unset($next['headers']['Authorization']);
				if (!$keep) {
					unset($next['body']);
				}
				return $this->exchange($keep ? $method : 'get', $location, $next, $redirectStep, $status, $followAlways, $depth + 1);
			}
			return $this->response($status, '', ['Location' => [$location]]);
		}

		return match ($step) {
			'token' => $this->response(200, (string)json_encode(['access_token' => 'TOKEN-VALUE-FOR-TESTS-ONLY', 'expires_in' => 3600])),
			'send', 'draft-send' => $this->response(202, ''),
			'draft' => $this->response(201, '{"id":"DRAFT-1"}'),
			'session' => $this->response(201, (string)json_encode([
				'uploadUrl' => self::HOST_A . '/upload/SESSION-1',
				'expirationDateTime' => '2030-01-01T00:00:00Z',
			])),
			// Graph answers 201 to the chunk that completes the upload, 200 to the others.
			'upload' => $this->response(self::isLastChunk($options) ? 201 : 200, '{}'),
			default => $this->response(200, '{}'),
		};
	}

	private static function stepOf(string $method, string $url): string {
		$path = (string)parse_url($url, PHP_URL_PATH);
		return match (true) {
			str_ends_with($path, '/oauth2/v2.0/token') => 'token',
			str_ends_with($path, '/sendMail') => 'send',
			str_ends_with($path, '/createUploadSession') => 'session',
			str_contains($path, '/upload/') => 'upload',
			(bool)preg_match('~/messages/[^/]+/send$~', $path) => 'draft-send',
			str_ends_with($path, '/messages') => 'draft',
			default => 'other:' . $method . ' ' . $path,
		};
	}

	private static function isLastChunk(array $options): bool {
		$range = (string)($options['headers']['Content-Range'] ?? '');
		return (bool)preg_match('~bytes \d+-(\d+)/(\d+)~', $range, $m) && (int)$m[1] + 1 === (int)$m[2];
	}

	/** @param array<string, list<string>> $headers */
	private function response(int $status, string $body, array $headers = []): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeaders')->willReturn($headers);
		$response->method('getHeader')->willReturnCallback(
			static fn (string $name): string => implode(', ', $headers[$name] ?? [])
		);
		return $response;
	}
}
