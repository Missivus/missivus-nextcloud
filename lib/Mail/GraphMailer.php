<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace OCA\Missivus\Mail;

use OC\Mail\Message as NextcloudMessage;
use OCA\Missivus\Adapter\HttpClient;
use OCA\Missivus\Adapter\Logger;
use OCA\Missivus\Adapter\TokenCache;
use OCA\Missivus\Service\ConfigService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\Mail\Events\BeforeMessageSent;
use OCP\Mail\IAttachment;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use Solvetus\Missivus\Auth\TokenProvider;
use Solvetus\Missivus\Exception\GraphException;
use Solvetus\Missivus\GraphMailer as GraphTransport;
use Solvetus\Missivus\Redactor;

/**
 * The IMailer decorator. Everything except send() delegates to core's mailer,
 * so message construction, templates and validation stay exactly Nextcloud's.
 * send() goes through Microsoft Graph when the app is enabled; while disabled
 * it is a pure pass-through.
 */
class GraphMailer implements IMailer {
	public function __construct(
		private IMailer $inner,
		private ConfigService $config,
		private MessageConverter $converter,
		private HttpClient $httpClient,
		private TokenCache $tokenCache,
		private Logger $logger,
		private IEventDispatcher $dispatcher,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function createMessage(): IMessage {
		return $this->inner->createMessage();
	}

	#[\Override]
	public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
		return $this->inner->createAttachment($data, $filename, $contentType);
	}

	#[\Override]
	public function createAttachmentFromPath(string $path, $contentType = null): IAttachment {
		return $this->inner->createAttachmentFromPath($path, $contentType);
	}

	#[\Override]
	public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate {
		return $this->inner->createEMailTemplate($emailId, $data);
	}

	#[\Override]
	public function validateMailAddress(string $email): bool {
		return $this->inner->validateMailAddress($email);
	}

	/**
	 * Mirrors core's contract: returns the failed recipients, throws when the
	 * message could not be sent. A Graph failure is logged once at error level
	 * (redacted, under a reference), recorded for the settings page, and then
	 * either handed to Nextcloud's own mailer (fallback on) or answered with a
	 * generic exception that carries only the reference (fallback off — the
	 * default). Never silent, in either position of the switch.
	 *
	 * The generic exception is what whoever triggered the mail can see. The
	 * redacted detail still names the tenant, the application and the mailbox,
	 * and core and other apps pass exception messages on: to their own log
	 * lines, and sometimes to the user. So it is generic for everybody, admins
	 * included; admins find the detail under the reference, in the log and on
	 * the settings page.
	 *
	 * @return string[] failed recipients
	 * @throws \Exception
	 */
	#[\Override]
	public function send(IMessage $message): array {
		if (!$this->config->isEnabled()) {
			return $this->inner->send($message);
		}
		if (!($message instanceof NextcloudMessage)) {
			// Same guard as core's own mailer.
			throw new \InvalidArgumentException('Object not of type ' . NextcloudMessage::class);
		}

		try {
			$this->sendViaGraph($message);
		} catch (\Throwable $e) {
			$redacted = $this->redactThrowable($e);
			$reference = $redacted->toPublic('Nextcloud log')->getReference();
			$this->logger->error('Missivus: sending through Microsoft Graph failed (reference ' . $reference . '): ' . $redacted->getMessage());
			$this->config->recordFailure('Reference ' . $reference . ': ' . $redacted->getMessage());
			if ($this->config->getBool('fallback_to_system')) {
				$this->logger->warning('Missivus: falling back to the Nextcloud system mailer (reference ' . $reference . ').');
				return $this->inner->send($message);
			}
			// No previous: hosts print exception chains.
			throw new GraphException($this->l->t(
				'The email could not be sent. An administrator can find the details in the Nextcloud log (reference: %s).',
				[$reference]
			));
		}
		$this->config->clearFailure();
		return [];
	}

	/**
	 * The test path: ignores the enabled switch and the fallback (a test that
	 * quietly succeeded over SMTP proves nothing about Graph) and throws the
	 * redacted failure for the caller to surface. Its callers are admin-only:
	 * the settings page's test button and occ missivus:test. A success clears
	 * the settings page's failure banner, as any successful Graph send does.
	 *
	 * @throws GraphException
	 */
	public function sendWithoutFallback(IMessage $message): void {
		if (!($message instanceof NextcloudMessage)) {
			throw new \InvalidArgumentException('Object not of type ' . NextcloudMessage::class);
		}
		try {
			$this->sendViaGraph($message);
		} catch (\Throwable $e) {
			throw $this->redactThrowable($e);
		}
		$this->config->clearFailure();
	}

	public function getInner(): IMailer {
		return $this->inner;
	}

	/** @throws GraphException */
	private function sendViaGraph(NextcloudMessage $message): void {
		$problem = $this->config->getConfigurationProblem();
		if ($problem !== null) {
			throw new GraphException('Missivus is enabled but cannot send: ' . $problem);
		}

		// Core dispatches this inside its send(); listeners keep seeing every
		// message on the Graph path too. On the fallback path core dispatches
		// again — accepted and documented in PLAN.md.
		$this->dispatcher->dispatchTyped(new BeforeMessageSent($message));

		// Core would fabricate a default From here; on the Graph path the From
		// is the configured From address (the sender mailbox when none is set)
		// regardless, and reproducing the fabricated address would only
		// manufacture a bogus warning and Reply-To on every send. An empty From
		// converts warning-free.
		$transport = $this->buildTransport();
		$graphMessage = $this->converter->convert(
			$message,
			$this->config->get('sender_mailbox'),
			$this->config->get('from_address')
		);
		foreach ($this->converter->getWarnings() as $warning) {
			$this->logger->warning($this->redactor()->redact($warning));
		}
		$transport->send($graphMessage);
	}

	private function buildTransport(): GraphTransport {
		$redactor = $this->redactor();
		$tokens = new TokenProvider(
			$this->config->buildCredentials(),
			$this->httpClient,
			$this->tokenCache,
			$redactor,
			$this->config->get('login_base_url'),
		);
		return new GraphTransport(
			$tokens,
			$this->httpClient,
			$redactor,
			$this->config->get('sender_mailbox'),
			$this->config->getBool('save_to_sent'),
			$this->config->get('graph_base_url'),
			$this->logger,
		);
	}

	/**
	 * Rebuilt per use so shape-matching still works while credentials are
	 * half-configured.
	 */
	private function redactor(): Redactor {
		return new Redactor($this->config->buildCredentials()->getSecretLiterals());
	}

	/**
	 * The single final redaction pass over anything that leaves as an
	 * exception: every string a failure carries goes through the redactor,
	 * whatever the failure was.
	 */
	private function redactThrowable(\Throwable $e): GraphException {
		$redactor = $this->redactor();
		if ($e instanceof GraphException) {
			return $this->explainSendAsDenied($e->redactedWith($redactor), $redactor);
		}
		return new GraphException($redactor->redact($e->getMessage()), 0, '');
	}

	/**
	 * Exchange answers a From address it will not send as with
	 * ErrorSendAsDenied, which on its own reads like a permissions problem on
	 * the app. When a From address is configured the admin gets the two real
	 * causes instead; the redacted Graph body stays attached for diagnosis.
	 * Without a From address the error means something else and is left alone.
	 */
	private function explainSendAsDenied(GraphException $e, Redactor $redactor): GraphException {
		if (stripos($e->getResponseBody(), 'ErrorSendAsDenied') === false) {
			return $e;
		}
		$explanation = $this->config->getSendAsDeniedExplanation();
		if ($explanation === null) {
			return $e;
		}
		return (new GraphException($explanation, $e->getHttpStatus(), $e->getResponseBody()))
			->redactedWith($redactor);
	}

	/**
	 * Redact an arbitrary string with the current credential literals — the
	 * OCS endpoint and occ commands run their output through this.
	 */
	public function redact(string $text): string {
		return $this->redactor()->redact($text);
	}
}
