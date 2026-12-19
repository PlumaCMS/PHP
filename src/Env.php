<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use RuntimeException;

/**
 * Secrets and per-machine values, as defined by ENV-SPEC. The real environment wins over
 * the file, and loading never changes it, so secrets are not passed on to other programs.
 */
final class Env
{
	/** @param array<string, string> $values */
	private function __construct(private readonly array $values)
	{
	}

	/** Reads PLUMA_ENV_FILE if it is set, otherwise $file. A missing file is empty. */
	public static function load(string $file): self
	{
		$file = getenv('PLUMA_ENV_FILE') ?: $file;
		if (! file_exists($file)) {
			return new self([]);
		}
		if (! is_file($file) || ! is_readable($file)) {
			throw new RuntimeException("Cannot read {$file}");
		}

		return new self(self::parse((string) file_get_contents($file)));
	}

	public function get(string $name): ?string
	{
		$real = getenv($name);
		$value = $real === false ? ($this->values[$name] ?? null) : $real;

		return $value === '' ? null : $value;
	}

	/**
	 * Errors give the line number only, because a line may hold a secret.
	 *
	 * @return array<string, string>
	 */
	public static function parse(string $text): array
	{
		$values = [];
		if (str_starts_with($text, "\u{FEFF}")) {
			$text = substr($text, 3);
		}
		foreach (explode("\n", $text) as $index => $line) {
			$fail = static fn(string $why) => throw new RuntimeException('.env line ' . ($index + 1) . ": {$why}", $index + 1);
			if (preg_match('//u', $line) !== 1) {
				$fail('not UTF-8');
			}
			$line = trim($line, " \t\r");
			if ($line === '' || $line[0] === '#') {
				continue;
			}
			if (preg_match('/^([A-Z_][A-Z0-9_]*)[ \t]*=[ \t]*(.*)$/sD', $line, $found) !== 1) {
				$fail('expected NAME=value');
			}
			[, $name, $raw] = $found;
			if (isset($values[$name])) {
				$fail('the name appears twice');
			}
			if ($raw === '' || ($raw[0] !== '"' && $raw[0] !== "'")) {
				if (preg_match('/[ \t]#/', $raw) === 1) {
					$fail('quote a value that contains a # after a space');
				}
				$values[$name] = $raw;
				continue;
			}
			$quoted = $raw[0] === '"' ? '/^"((?:[^"\\\\]|\\\\[\\\\"nt])*)"(?:[ \t]+#.*)?$/sD' : "/^'([^']*)'(?:[ \t]+#.*)?$/sD";
			if (preg_match($quoted, $raw, $found) !== 1) {
				$fail('bad quoted value');
			}
			$values[$name] = $raw[0] === '"'
				? strtr($found[1], ['\\\\' => '\\', '\\"' => '"', '\\n' => "\n", '\\t' => "\t"])
				: $found[1];
		}

		return $values;
	}
}
