<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Solvetus
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace OCA\Missivus\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The translation files against the code: every string the app passes to t() (PHP and JS) is in
 * every language, no language keeps a string the code no longer uses, each .js file says exactly
 * what its .json says, and every translation keeps the placeholders of its English string.
 */
class L10nTest extends TestCase {
	private const LANGUAGES = ['de', 'de_DE', 'es', 'fr', 'it', 'pt_PT'];

	private static function root(): string {
		return dirname(__DIR__, 2);
	}

	/** @return array<string, true> every string passed to t(), from lib/, templates/ and js/ */
	public static function sourceStrings(): array {
		$strings = [];
		$files = array_merge(
			glob(self::root() . '/templates/*.php') ?: [],
			self::phpFiles(self::root() . '/lib'),
		);
		foreach ($files as $file) {
			$tokens = token_get_all((string)file_get_contents($file));
			$tokens = array_values(array_filter($tokens, static fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
			foreach ($tokens as $i => $token) {
				if (is_array($token) && $token[0] === T_STRING && $token[1] === 't'
					&& is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_OBJECT_OPERATOR
					&& ($tokens[$i + 1] ?? null) === '('
					&& is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING) {
					$strings[self::phpLiteral($tokens[$i + 2][1])] = true;
				}
			}
		}
		foreach (glob(self::root() . '/js/*.js') ?: [] as $file) {
			preg_match_all("~\\bt\\(\\s*'missivus'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'~", (string)file_get_contents($file), $m);
			foreach ($m[1] as $literal) {
				$strings[stripcslashes($literal)] = true;
			}
		}
		ksort($strings);
		return $strings;
	}

	/** @return list<string> */
	private static function phpFiles(string $dir): array {
		$files = [];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			// The vendored transport is English-only by design and never calls t().
			if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), '/lib/Vendor/')) {
				$files[] = $file->getPathname();
			}
		}
		sort($files);
		return $files;
	}

	private static function phpLiteral(string $literal): string {
		$quote = $literal[0];
		$body = substr($literal, 1, -1);
		return $quote === "'"
			? str_replace(["\\\\", "\\'"], ["\\", "'"], $body)
			: stripcslashes($body);
	}

	/** @return array{translations: array<string, string>, pluralForm: string} */
	private static function json(string $lang): array {
		$data = json_decode((string)file_get_contents(self::root() . "/l10n/$lang.json"), true, 512, JSON_THROW_ON_ERROR);
		return $data;
	}

	/** @return list<string> placeholders such as %s, %1$s, %n, sorted */
	private static function placeholders(string $text): array {
		preg_match_all('/%(?:\d+\$)?[sdn]/', $text, $m);
		$found = $m[0];
		sort($found);
		return $found;
	}

	public function testTheLanguagesAreTheOnesWeShip(): void {
		$files = array_map(static fn (string $f): string => basename($f, '.json'), glob(self::root() . '/l10n/*.json') ?: []);
		sort($files);
		$this->assertSame(self::LANGUAGES, $files);
	}

	public function testTheExtractorFindsTheCode(): void {
		// Without this, an extractor that finds nothing would make every other test pass.
		$strings = self::sourceStrings();
		$this->assertGreaterThan(50, count($strings));
		$this->assertArrayHasKey('Send test email', $strings, 'a template string');
		$this->assertArrayHasKey('Sending failed.', $strings, 'a JS string');
		$this->assertArrayHasKey('Unknown setting.', $strings, 'a lib/ string');
	}

	public function testEveryStringIsTranslatedInEveryLanguageAndNothingElse(): void {
		$source = array_keys(self::sourceStrings());
		$problems = [];
		foreach (self::LANGUAGES as $lang) {
			$keys = array_keys(self::json($lang)['translations']);
			foreach (array_diff($source, $keys) as $missing) {
				$problems[] = "$lang: missing \"$missing\"";
			}
			foreach (array_diff($keys, $source) as $stale) {
				$problems[] = "$lang: not used by the code \"$stale\"";
			}
			foreach (self::json($lang)['translations'] as $key => $value) {
				if (!is_string($value) || trim($value) === '') {
					$problems[] = "$lang: empty translation for \"$key\"";
				}
			}
		}
		$this->assertSame([], $problems, implode("\n", $problems));
	}

	public function testEveryTranslationKeepsThePlaceholders(): void {
		$problems = [];
		foreach (self::LANGUAGES as $lang) {
			foreach (self::json($lang)['translations'] as $key => $value) {
				if (self::placeholders($key) !== self::placeholders((string)$value)) {
					$problems[] = "$lang: \"$key\" has " . implode(',', self::placeholders($key)) . ', the translation ' . implode(',', self::placeholders((string)$value));
				}
			}
		}
		$this->assertSame([], $problems, implode("\n", $problems));
	}

	public function testEachJsFileSaysWhatItsJsonSays(): void {
		foreach (self::LANGUAGES as $lang) {
			$js = (string)file_get_contents(self::root() . "/l10n/$lang.js");
			$this->assertSame(1, preg_match('/^OC\.L10N\.register\(\s*"missivus",\s*(\{.*\}),\s*("(?:[^"\\\\]|\\\\.)*")\);\s*$/s', $js, $m), "$lang.js has an unexpected shape");
			$json = self::json($lang);
			$this->assertSame($json['translations'], json_decode($m[1], true, 512, JSON_THROW_ON_ERROR), "$lang.js and $lang.json differ");
			$this->assertSame($json['pluralForm'], json_decode($m[2], true), "$lang.js and $lang.json differ in the plural form");
		}
	}
}
