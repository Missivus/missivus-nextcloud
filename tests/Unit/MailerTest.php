<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace OCA\Missivus\Tests\Unit;

use OCA\Missivus\Tests\Support\MissivusTestCase;
use OCP\Mail\Events\BeforeMessageSent;
use Solvetus\Missivus\Exception\GraphException;

class MailerTest extends MissivusTestCase {
	public function testWhenSwitchedOffNextcloudsOwnMailerIsUsedWithoutTouchingGraph(): void {
		$this->configure(['graph_enabled' => '0']);
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $mailer->send($message));
		$this->assertCount(1, $this->innerSends);
		$this->assertCount(0, $this->httpRequests, 'being switched off must not touch Graph');
		$this->assertSame([], $this->logged('error'));
	}

	public function testEnabledSendRejectsForeignMessageObjectsLikeCoreDoes(): void {
		$this->configure();
		$mailer = $this->makeMailer();
		$this->expectException(\InvalidArgumentException::class);
		$mailer->send($this->createStub(\OCP\Mail\IMessage::class));
	}

	public function testTheHappyPathSendsThroughGraphAndReturnsNoFailedRecipients(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org' => 'Some One']);
		$message->setSubject('Hello');
		$message->setPlainBody('Body');

		$this->assertSame([], $mailer->send($message));
		$this->assertCount(0, $this->innerSends);
		$this->assertCount(2, $this->httpRequests);
		$this->assertSame(
			'https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token',
			$this->httpRequests[0]['url']
		);
		$this->assertSame(
			'https://graph.microsoft.com/v1.0/users/noreply%40example.com/sendMail',
			$this->httpRequests[1]['url']
		);
		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertSame('Hello', $payload['message']['subject']);
		$this->assertSame('noreply@example.com', $payload['message']['from']['emailAddress']['address']);
		$this->assertFalse($payload['saveToSentItems']);
	}

	public function testAFromAddressIsUsedInThePayloadWhileTheMailboxStaysInTheUrl(): void {
		$this->configure(['from_address' => 'alias@example.com']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $mailer->send($message));
		$this->assertSame(
			'https://graph.microsoft.com/v1.0/users/noreply%40example.com/sendMail',
			$this->httpRequests[1]['url'],
			'the Graph call still targets the mailbox, not the From address'
		);
		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertSame('alias@example.com', $payload['message']['from']['emailAddress']['address']);
		$this->assertSame([], $this->logged('warning'));
	}

	public function testAnEmptyFromAddressSendsAsTheMailboxLikeZeroPointOneOne(): void {
		$this->configure(['from_address' => '']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $mailer->send($message));
		$this->assertSame(
			'https://graph.microsoft.com/v1.0/users/noreply%40example.com/sendMail',
			$this->httpRequests[1]['url']
		);
		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertSame('noreply@example.com', $payload['message']['from']['emailAddress']['address']);
		$this->assertSame([], $this->logged('warning'));
	}

	public function testARequestedMailboxFromDoesNotWarnWhenAFromAddressIsConfigured(): void {
		$this->configure(['from_address' => 'alias@example.com']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setFrom(['noreply@example.com']);
		$message->setTo(['someone@example.org']);

		$mailer->send($message);
		$this->assertSame([], $this->logged('warning'));
	}

	public function testBeforeMessageSentIsDispatchedOnTheGraphPath(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$this->assertCount(1, $this->dispatchedEvents);
		$this->assertInstanceOf(BeforeMessageSent::class, $this->dispatchedEvents[0]);
		$this->assertSame($message, $this->dispatchedEvents[0]->getMessage());
	}

	public function testSaveToSentItemsIsHonoured(): void {
		$this->configure(['save_to_sent' => '1']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertTrue($payload['saveToSentItems']);
	}

	public function testADifferingFromIsForcedWithAWarningAndKeptAsReplyTo(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setFrom(['ceo@example.com' => 'The CEO']);
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertSame('noreply@example.com', $payload['message']['from']['emailAddress']['address']);
		$this->assertSame('The CEO', $payload['message']['from']['emailAddress']['name']);
		$this->assertSame('ceo@example.com', $payload['message']['replyTo'][0]['emailAddress']['address']);
		$warnings = $this->logged('warning');
		$this->assertCount(1, $warnings);
		$this->assertStringContainsString('forcing From', $warnings[0]);
		$this->assertStringContainsString('ceo@example.com', $warnings[0]);
		$this->assertStringContainsString('mail_from_address', $warnings[0]);
	}

	public function testAMatchingFromProducesNoWarning(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setFrom(['NoReply@Example.com' => 'Nextcloud']);
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$this->assertSame([], $this->logged('warning'));
		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertArrayNotHasKey('replyTo', $payload['message']);
	}

	public function testAnExplicitReplyToIsNeverClobberedByTheForcedFrom(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setFrom(['ceo@example.com']);
		$message->setReplyTo(['support@example.com' => 'Support']);
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertCount(1, $payload['message']['replyTo']);
		$this->assertSame('support@example.com', $payload['message']['replyTo'][0]['emailAddress']['address']);
	}

	public function testAnEmptyFromConvertsWarningFree(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);
		$mailer->send($message);

		$this->assertSame([], $this->logged('warning'));
		$payload = json_decode($this->httpRequests[1]['options']['body'], true);
		$this->assertArrayNotHasKey('replyTo', $payload['message']);
	}

	public function testWithTheFallbackOffAFailureIsLoggedRecordedAndRethrown(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(503, '{"error":{"code":"ServiceUnavailable"}}');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$reference = $this->assertPublicFailure($e);
		}
		$this->assertCount(0, $this->innerSends, 'fallback off must never reach the inner mailer');
		$errors = $this->logged('error');
		$this->assertCount(1, $errors, 'one log line per failure');
		$this->assertStringContainsString('ServiceUnavailable', $errors[0]);
		$this->assertStringContainsString('(reference ' . $reference . ')', $errors[0]);
		$this->assertStringContainsString('ServiceUnavailable', $this->appConfigValues['last_error'] ?? '', 'the failure must surface on the settings page');
		$this->assertStringContainsString('Reference ' . $reference, $this->appConfigValues['last_error'] ?? '');
	}

	public function testThePublicFailureNamesNothingOfTheTenant(): void {
		$body = '{"error":{"code":"ErrorAccessDenied","message":"Access denied for tenant contoso.onmicrosoft.com, app 11111111-2222-3333-4444-555555555555, mailbox noreply@example.com"}}';
		$this->configure();
		$this->queueToken();
		$this->queueResponse(403, $body);
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);
		$message->setSubject('Private subject');

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertPublicFailure($e);
			foreach (['contoso', '11111111-2222', 'noreply@example.com', 'ErrorAccessDenied', 'Graph', 'HTTP', 'Private subject', 'someone@example.org'] as $needle) {
				$this->assertStringNotContainsString($needle, $e->getMessage());
			}
		}
		$this->assertStringContainsString('ErrorAccessDenied', $this->logged('error')[0]);
		$this->assertStringNotContainsString('Private subject', $this->logged('error')[0]);
	}

	public function testEveryFailureGetsItsOwnReference(): void {
		$this->configure(['client_secret' => '']);
		$mailer = $this->makeMailer();
		$references = [];
		foreach ([1, 2] as $attempt) {
			$message = $this->makeMessage();
			$message->setTo(['someone@example.org']);
			try {
				$mailer->send($message);
				$this->fail('expected a GraphException');
			} catch (GraphException $e) {
				$references[] = $this->assertPublicFailure($e);
			}
		}
		$this->assertNotSame($references[0], $references[1]);
	}

	public function testASuccessfulSendClearsTheFailureBanner(): void {
		$this->configure(['last_error' => 'Reference 0badc0de: Missivus: Graph rejected the message (HTTP 503)', 'last_error_at' => '1700000000']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $this->makeMailer()->send($message));
		$this->assertSame('', $this->appConfigValues['last_error']);
		$this->assertSame('', $this->appConfigValues['last_error_at']);
	}

	public function testATestSendClearsTheFailureBannerToo(): void {
		// The settings page's test button and occ missivus:test both go through sendWithoutFallback().
		$this->configure(['last_error' => 'Reference 0badc0de: old failure', 'last_error_at' => '1700000000']);
		$this->queueToken();
		$this->queueResponse(202, '');
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->makeMailer()->sendWithoutFallback($message);
		$this->assertSame('', $this->appConfigValues['last_error']);
	}

	public function testASuccessfulSendWritesNothingWhenThereIsNoBanner(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->makeMailer()->send($message);
		$this->assertArrayNotHasKey('last_error', $this->appConfigFlags, 'no appconfig write per mail');
	}

	public function testAFallbackSuccessKeepsTheBannerBecauseGraphStillFailed(): void {
		$this->configure(['fallback_to_system' => '1']);
		$this->queueToken();
		$this->queueResponse(503, '{"error":{"code":"ServiceUnavailable"}}');
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $this->makeMailer()->send($message));
		$this->assertStringContainsString('ServiceUnavailable', $this->appConfigValues['last_error'] ?? '');
	}

	/** @return string the reference */
	private function assertPublicFailure(GraphException $e): string {
		$this->assertSame(1, preg_match(
			'/^The email could not be sent\. An administrator can find the details in the Nextcloud log \(reference: ([0-9a-f]{8})\)\.$/',
			$e->getMessage(),
			$m
		), 'not the public message: ' . $e->getMessage());
		$this->assertNull($e->getPrevious(), 'hosts print exception chains');
		$this->assertSame(0, $e->getHttpStatus());
		$this->assertSame('', $e->getResponseBody());
		return $m[1];
	}

	/** What admins see: the settings page and the log. */
	private function adminDetail(): string {
		return ($this->appConfigValues['last_error'] ?? '') . "\n" . implode("\n", $this->logged('error'));
	}

	public function testWithTheFallbackOnTheInnerMailerSendsAndTheFailureIsStillLogged(): void {
		$this->configure(['fallback_to_system' => '1']);
		$this->queueToken();
		$this->queueResponse(503, '{"error":{"code":"ServiceUnavailable"}}');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		$this->assertSame([], $mailer->send($message));
		$this->assertCount(1, $this->innerSends);
		$this->assertStringContainsString('ServiceUnavailable', $this->logged('error')[0]);
		$this->assertStringContainsString('falling back', implode(' ', $this->logged('warning')));
	}

	public function testEnabledButUnconfiguredFailsLoudlyNamingTheMissingPart(): void {
		$this->configure(['client_secret' => '']);
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('client secret', $this->adminDetail());
		$this->assertCount(0, $this->httpRequests, 'a configuration problem must not produce traffic');
		$this->assertCount(1, $this->logged('error'));
	}

	public function testAnInvalidFromAddressFailsBeforeAnyGraphCall(): void {
		$this->configure(['from_address' => 'not-an-address']);
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('From address', $this->adminDetail());
		$this->assertCount(0, $this->httpRequests, 'a configuration problem must not produce traffic');
	}

	public function testSendAsDeniedWithAFromAddressNamesBothCausesEverywhere(): void {
		$body = '{"error":{"code":"ErrorSendAsDenied","message":"The user account does not have permission to send as this user."}}';
		$this->configure(['from_address' => 'alias@example.com']);
		$this->queueToken();
		$this->queueResponse(403, $body);
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertPublicFailure($e);
		}
		foreach (['alias@example.com', 'noreply@example.com', 'not an alias', 'SendFromAliasEnabled', 'user mailbox', 'not officially support', 'ErrorSendAsDenied'] as $needle) {
			$this->assertStringContainsString($needle, $this->appConfigValues['last_error'] ?? '');
		}
		// The settings page (last_error) and the log carry the same explanation.
		$this->assertStringContainsString('SendFromAliasEnabled', $this->appConfigValues['last_error'] ?? '');
		$this->assertStringContainsString('SendFromAliasEnabled', $this->logged('error')[0]);

		// The test endpoint and occ missivus:test use sendWithoutFallback().
		$this->queueResponse(403, $body);
		try {
			$mailer->sendWithoutFallback($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertStringContainsString('SendFromAliasEnabled', $e->getMessage());
			$this->assertStringContainsString('alias@example.com', $e->getMessage());
		}
	}

	public function testSendAsDeniedWithoutAFromAddressKeepsTheRawGraphError(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(403, '{"error":{"code":"ErrorSendAsDenied"}}');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('ErrorSendAsDenied', $this->adminDetail());
		$this->assertStringNotContainsString('SendFromAliasEnabled', $this->adminDetail());
	}

	public function testSendWithoutFallbackIgnoresTheEnabledSwitchAndTheFallback(): void {
		$this->configure(['graph_enabled' => '0', 'fallback_to_system' => '1']);
		$this->queueToken();
		$this->queueResponse(400, '{"error":{"code":"ErrorInvalidRecipients"}}');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->sendWithoutFallback($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertStringContainsString('ErrorInvalidRecipients', $e->getMessage() . $e->getResponseBody());
		}
		$this->assertCount(0, $this->innerSends, 'the test path must never quietly succeed over the fallback');
		$this->assertCount(2, $this->httpRequests, 'the test path sends even while the switch is off');
	}

	public function testAnEntraErrorEchoingTheSecretIsRedactedEverywhere(): void {
		$this->configure();
		$this->queueResponse(401, '{"error":"invalid_client","error_description":"Bad secret hunter2-correct-horse-battery supplied"}');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertNoSecretIn($e->getMessage(), 'the exception message');
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('invalid_client', $this->adminDetail());
		foreach ($this->logLines as $line) {
			$this->assertNoSecretIn($line['message'], 'the log');
		}
		$this->assertNoSecretIn($this->appConfigValues['last_error'] ?? '', 'the settings-page surface');
	}

	public function testAPoisonedGraphBaseUrlNeverLeaksItsCredentials(): void {
		$this->configure();
		$this->systemValues['missivus'] = [
			'graph_base_url' => 'https://admin:hunter2-correct-horse-battery@graph.evil.test/?access_token=TOKEN-VALUE#FRAGMENT-VALUE',
		];
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertNoSecretIn($e->getMessage(), 'the exception');
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('graph_base_url', $this->adminDetail());
		$this->assertCount(0, $this->httpRequests, 'nothing may leave the process towards a poisoned endpoint');
		foreach ($this->logLines as $line) {
			$this->assertNoSecretIn($line['message'], 'the log');
		}
		$this->assertNoSecretIn($this->appConfigValues['last_error'] ?? '', 'the settings-page surface');
	}

	public function testAPoisonedLoginBaseUrlNeverLeaksItsCredentials(): void {
		$this->configure();
		$this->systemValues['missivus'] = [
			'login_base_url' => 'https://login.evil.test/?client_secret=SECRET-VALUE',
		];
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);

		try {
			$mailer->send($message);
			$this->fail('expected a GraphException');
		} catch (GraphException $e) {
			$this->assertNoSecretIn($e->getMessage(), 'the exception');
			$this->assertPublicFailure($e);
		}
		$this->assertStringContainsString('login_base_url', $this->adminDetail());
		$this->assertCount(0, $this->httpRequests);
		foreach ($this->logLines as $line) {
			$this->assertNoSecretIn($line['message'], 'the log');
		}
	}

	public function testTheTokenIsCachedAndReused(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(202, '');
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$first = $this->makeMessage();
		$first->setTo(['someone@example.org']);
		$second = $this->makeMessage();
		$second->setTo(['other@example.org']);

		$mailer->send($first);
		$mailer->send($second);
		$tokenRequests = array_filter(
			$this->httpRequests,
			static fn (array $r): bool => str_contains($r['url'], 'oauth2/v2.0/token')
		);
		$this->assertCount(1, $tokenRequests, 'the second send must reuse the cached token');
		$this->assertGreaterThan(0, count($this->cacheWrites));
		$this->assertSame(3300, $this->cacheWrites[0]['ttl'], 'expires_in minus the safety margin');
	}

	public function testALargeAttachmentTakesTheDraftUploadSessionPath(): void {
		$this->configure();
		$this->queueToken();
		$this->queueResponse(201, '{"id":"DRAFT-1"}');
		$this->queueResponse(201, '{"uploadUrl":"https://outlook.office.com/upload/SESSION-CAPABILITY-URL","expirationDateTime":"2026-01-01T00:00:00Z"}');
		$this->queueResponse(200, '{}');
		$this->queueResponse(201, '{}');
		$this->queueResponse(202, '');
		$mailer = $this->makeMailer();
		$message = $this->makeMessage();
		$message->setTo(['someone@example.org']);
		$message->setSubject('Big');
		$message->getSymfonyEmail()->attach(str_repeat('A', 4 * 1024 * 1024), 'big.bin', 'application/octet-stream');

		$this->assertSame([], $mailer->send($message));
		$urls = array_column($this->httpRequests, 'url');
		$this->assertStringContainsString('/messages', $urls[1], 'a draft is created');
		$this->assertStringContainsString('createUploadSession', $urls[2]);
		$this->assertStringContainsString('outlook.office.com/upload', $urls[3], 'chunks go to the session URL');
		$this->assertStringContainsString('/send', end($urls));
	}

	public function testEverythingElseDelegatesToTheInnerMailer(): void {
		$this->configure();
		$mailer = $this->makeMailer();
		$this->assertInstanceOf(\OC\Mail\Message::class, $mailer->createMessage());
		$this->assertTrue($mailer->validateMailAddress('valid@example.com'));
		$this->assertFalse($mailer->validateMailAddress('not-an-address'));
	}
}
