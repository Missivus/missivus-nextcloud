<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The real-stack gates, run inside a Nextcloud container by tests/Integration/run-gates.sh.
 *
 *     php gate.php cert     <dir>                  write the mock hosts' TLS certificate
 *     php gate.php redirect <dir>                  the redirect matrix, one process per case
 *     php gate.php one      <dir> <status> <step>  one redirect case (called by "redirect")
 *     php gate.php fail     <dir>                  configure, then make host A refuse every send
 *     php gate.php succeed  <dir>                  configure, then let host A accept every send
 *
 * Every send goes through the IMailer Nextcloud hands out (the Missivus decorator), Nextcloud's own
 * HTTP client and its bundled Guzzle, against two TLS mock hosts on the loopback interface. Host A
 * plays Microsoft; host B is where a redirect points. The redirect gate passes when host B's
 * journal stays empty and no canary reaches the exception, the log or the settings page.
 */

$root = getenv('NC_ROOT') ?: '/var/www/html';
[, $mode, $dir] = $argv + [null, null, null];
if ($mode === null || $dir === null) {
	fwrite(STDERR, "usage: php gate.php <cert|redirect|one|fail|succeed> <dir> [status step]\n");
	exit(2);
}

const REDIRECTS = [301, 302, 303, 307, 308];
const SMALL_STEPS = ['token', 'send'];
const LARGE_STEPS = ['draft', 'session', 'upload', 'draft-send'];

if ($mode === 'cert') {
	writeCertificate($dir);
	canaries($dir);   // the mock hosts read them at start
	exit(0);
}

if ($mode === 'redirect') {
	$problems = [];
	$cases = 0;
	foreach (REDIRECTS as $status) {
		foreach (array_merge(SMALL_STEPS, LARGE_STEPS) as $step) {
			$cases++;
			$output = [];
			exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' one ' . escapeshellarg($dir) . " $status $step 2>&1", $output, $code);
			$result = json_decode((string)end($output), true);
			if (!is_array($result)) {
				$problems[] = "$status at $step: no result: " . implode(' | ', $output);
				continue;
			}
			foreach ($result['problems'] as $problem) {
				$problems[] = "$status at $step: $problem";
			}
			echo str_pad("$status at $step", 20) . ($result['problems'] === [] ? 'ok    ' : 'FAIL  ') . $result['failure'] . "\n";
		}
	}
	foreach (logLeaks($root, canaries($dir)) as $leak) {
		$problems[] = 'nextcloud.log: ' . $leak;
	}
	echo "\n$cases cases, " . count($problems) . " problems\n";
	foreach ($problems as $problem) {
		echo "  - $problem\n";
	}
	exit($problems === [] ? 0 : 1);
}

// Everything below runs inside Nextcloud.
require_once $root . '/lib/base.php';
\OC_App::loadApps();

$mailer = \OCP\Server::get(\OCP\Mail\IMailer::class);
if (!($mailer instanceof \OCA\Missivus\Mail\GraphMailer)) {
	fwrite(STDERR, 'IMailer is ' . get_class($mailer) . ", not the Missivus decorator\n");
	exit(2);
}
configure($dir);

if ($mode === 'one') {
	$status = (int)$argv[3];
	$step = (string)$argv[4];
	$canaries = canaries($dir);
	setScenario($dir, ['step' => $step, 'status' => $status, 'location' => true]);
	file_put_contents($dir . '/a.journal', '');
	file_put_contents($dir . '/b.journal', '');

	$failure = '';
	$problems = [];
	try {
		$mailer->send(gateMessage($mailer, in_array($step, LARGE_STEPS, true)));
		$problems[] = 'the send succeeded';
	} catch (\Throwable $e) {
		$failure = $e->getMessage();
	}

	$b = journal($dir, 'b');
	if ($b !== []) {
		$seen = array_map(static function (array $request) use ($canaries): string {
			$carried = array_keys(array_filter($canaries, static fn (string $c): bool => str_contains($request['head'] . $request['body'], $c)));
			return $request['method'] . ' ' . strtok($request['path'], '?') . ($carried === [] ? '' : ' carrying ' . implode('+', $carried));
		}, $b);
		$problems[] = 'host B was contacted: ' . implode('; ', $seen);
	}
	$aSteps = array_map(static fn (array $r): string => $r['method'] . ' ' . strtok($r['path'], '?'), journal($dir, 'a'));
	if (!array_filter($aSteps, static fn (string $s): bool => stepOf($s) === $step)) {
		$problems[] = 'the redirecting step was never reached: ' . implode(', ', $aSteps);
	}
	$lastError = \OCP\Server::get(\OCP\IAppConfig::class)->getValueString('missivus', 'last_error', '', lazy: true);
	// Credentials and the upload capability never; nor anything of where the redirect pointed.
	$never = array_intersect_key($canaries, array_flip(['secret', 'token', 'upload'])) + ['host B' => '127.0.0.2'];
	foreach (['exception' => $failure, 'settings page' => $lastError] as $where => $text) {
		foreach ($never as $name => $canary) {
			if (str_contains($text, $canary)) {
				$problems[] = "the $where carries the $name";
			}
		}
	}
	echo json_encode(['failure' => $failure, 'problems' => $problems], JSON_UNESCAPED_SLASHES) . "\n";
	exit(0);
}

if ($mode === 'fail' || $mode === 'succeed') {
	// fail: every send step answers 403 with a body naming the tenant, the app and the mailbox, as a
	// real Graph error does. succeed: host A behaves like a working Microsoft.
	$canaries = canaries($dir);
	setScenario($dir, $mode === 'fail' ? [
		'step' => 'send',
		'status' => 403,
		'body' => json_encode(['error' => [
			'code' => 'ErrorAccessDenied',
			'message' => 'Access to OData is disabled for tenant ' . $canaries['tenant'] . ', app ' . $canaries['client']
				. ', mailbox ' . $canaries['sender'] . '.',
		]]),
	] : null);
	echo "configured ($mode)\n";
	exit(0);
}

fwrite(STDERR, "unknown mode $mode\n");
exit(2);

function canaries(string $dir): array {
	$file = $dir . '/canaries.json';
	if (!is_file($file)) {
		// New canaries every run. Letters and digits only, so no encoding can hide one.
		file_put_contents($file, json_encode([
			'secret' => 'MSVSEC' . bin2hex(random_bytes(8)),
			'tenant' => 'msvtenant' . bin2hex(random_bytes(6)) . '.onmicrosoft.com',
			'client' => 'c0ffee00-' . substr(bin2hex(random_bytes(2)), 0, 4) . '-4000-8000-' . bin2hex(random_bytes(6)),
			'sender' => 'msvbox' . bin2hex(random_bytes(4)) . '@sender.test',
			'token' => 'MSVTOK' . bin2hex(random_bytes(10)),
			'upload' => 'MSVUPL' . bin2hex(random_bytes(8)),
		]));
	}
	return json_decode((string)file_get_contents($file), true);
}

function configure(string $dir): void {
	$canaries = canaries($dir);
	$config = \OCP\Server::get(\OCA\Missivus\Service\ConfigService::class);
	foreach ([
		'enabled' => '1',
		'tenant_id' => $canaries['tenant'],
		'client_id' => $canaries['client'],
		'auth_method' => 'secret',
		'client_secret' => $canaries['secret'],
		'sender_mailbox' => $canaries['sender'],
		'fallback_to_system' => '0',
	] as $key => $value) {
		$config->set($key, $value);
	}
	$a = trim((string)file_get_contents($dir . '/a.base'));
	\OCP\Server::get(\OCP\IConfig::class)->setSystemValue('missivus', [
		'login_base_url' => $a,
		'graph_base_url' => $a,
	]);
}

function setScenario(string $dir, ?array $scenario): void {
	file_put_contents($dir . '/scenario.tmp', json_encode($scenario));
	rename($dir . '/scenario.tmp', $dir . '/scenario');
}

function gateMessage(\OCP\Mail\IMailer $mailer, bool $large): \OCP\Mail\IMessage {
	$message = $mailer->createMessage();
	$message->setTo(['someone@example.org']);
	$message->setSubject('Missivus gate');
	$message->setPlainBody('Gate.');
	if ($large) {
		// Above the 3 MB threshold and above one 3,276,800-byte chunk, so the upload takes two PUTs.
		$message->attach($mailer->createAttachment(str_repeat('A', 3500000), 'big.bin', 'application/octet-stream'));
	}
	return $message;
}

function journal(string $dir, string $role): array {
	$lines = array_filter(explode("\n", (string)@file_get_contents($dir . '/' . $role . '.journal')));
	return array_map(static fn (string $l): array => json_decode($l, true), array_values($lines));
}

function stepOf(string $request): string {
	[$method, $path] = explode(' ', $request, 2);
	return match (true) {
		str_ends_with($path, '/oauth2/v2.0/token') => 'token',
		str_ends_with($path, '/sendMail') => 'send',
		str_ends_with($path, '/createUploadSession') => 'session',
		(bool)preg_match('~/messages/[^/]+/send$~', $path) => 'draft-send',
		str_ends_with($path, '/messages') => 'draft',
		$method === 'PUT' && $path === '/upload' => 'upload',
		default => 'other',
	};
}

/** @return list<string> */
function logLeaks(string $root, array $canaries): array {
	$leaks = [];
	foreach (glob($root . '/data/*.log') ?: [] as $file) {
		$text = (string)file_get_contents($file);
		foreach (['secret', 'token', 'upload'] as $name) {
			if (str_contains($text, $canaries[$name])) {
				$leaks[] = basename($file) . " carries the $name";
			}
		}
	}
	return $leaks;
}

function writeCertificate(string $dir): void {
	file_put_contents($dir . '/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[san]\nsubjectAltName=IP:127.0.0.1,IP:127.0.0.2\nbasicConstraints=CA:TRUE\n");
	$options = ['config' => $dir . '/openssl.cnf', 'x509_extensions' => 'san', 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
	$key = openssl_pkey_new($options);
	$csr = openssl_csr_new(['commonName' => 'missivus gate'], $key, $options);
	$certificate = openssl_csr_sign($csr, null, $key, 2, $options, random_int(1, PHP_INT_MAX));
	openssl_x509_export($certificate, $public);
	openssl_pkey_export($key, $private, null, $options);
	file_put_contents($dir . '/ca.pem', $public);
	file_put_contents($dir . '/mock.pem', $public . $private);
}
