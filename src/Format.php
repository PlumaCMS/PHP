<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/**
 * Lays out a finished document so its source can be read.
 *
 * Line breaks and indentation go only beside block elements, where a browser
 * ignores them. Inline elements and raw text stay as they are.
 */
final class Format
{
	/** Elements that start on their own line, with their children indented. */
	private const CONTAINERS = ['html', 'head', 'body', 'header', 'footer', 'main', 'nav', 'section', 'article', 'aside', 'div', 'ul', 'ol', 'dl', 'form', 'fieldset', 'figure', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'blockquote', 'details'];

	/** Elements that start on their own line, and stay on it unless they hold a block. */
	private const LINES = ['title', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'dt', 'dd', 'td', 'th', 'caption', 'figcaption', 'legend', 'summary', 'pre', 'script', 'style'];

	/** Elements with no closing tag, which still take a line. */
	private const VOIDS = ['meta', 'link', 'hr'];

	private const TOKEN = '~<!--.*?-->|<(?:pre|textarea|script|style)\b(?>"[^"]*"|\'[^\']*\'|[^\'">]+)*+>.*?</(?:pre|textarea|script|style)\s*>|<[!/]?[a-zA-Z](?>"[^"]*"|\'[^\']*\'|[^\'">]+)*+>|[^<]++|<~si';

	public static function document(string $html): string
	{
		if (! preg_match_all(self::TOKEN, $html, $matches)) {
			return $html;
		}

		$out = '';
		/** @var list<array{0: string, 1: bool}> Open elements, and whether each holds a line of its own. */
		$open = [];
		$break = false;
		foreach ($matches[0] as $token) {
			preg_match('~^<(/?)([a-zA-Z][a-zA-Z0-9-]*)~', $token, $tag);
			$name = strtolower($tag[2] ?? '');
			$closing = ($tag[1] ?? '') === '/';
			$container = in_array($name, self::CONTAINERS, true);
			$block = $container || in_array($name, self::LINES, true) || in_array($name, self::VOIDS, true);

			if ($token[0] !== '<') {
				if (trim($token) === '') {
					// A space between inline elements is visible; keep one.
					$out .= $break ? '' : (str_contains($token, "\n") ? "\n" . str_repeat("\t", self::depth($open)) : $token);
					continue;
				}
				if ($break) {
					$out = rtrim($out) . "\n" . str_repeat("\t", self::depth($open));
					$token = ltrim($token);
					$break = false;
				}
				$out .= preg_replace('/\n[ \t\r\n]*/', "\n" . str_repeat("\t", self::depth($open)), $token);
				continue;
			}

			if ($closing && $block) {
				$at = null;
				for ($i = count($open) - 1; $i >= 0; $i--) {
					if ($open[$i][0] === $name) {
						$at = $i;
						break;
					}
				}
				if ($at !== null) {
					$broken = $open[$at][1];
					$open = array_slice($open, 0, $at);
					// Also when its text already ended on a new line.
					if ($broken || ($container && preg_match('/\n\t*$/D', substr($out, -64)))) {
						$out = rtrim($out) . "\n" . str_repeat("\t", self::depth($open));
					}
				}
				$out .= $token;
				$break = true;
				continue;
			}

			// `<li>` and `<p>` may be left unclosed.
			if (in_array($name, ['li', 'p'], true) && ($open[count($open) - 1][0] ?? '') === $name) {
				array_pop($open);
			}

			if ($block || $break) {
				if ($open !== []) {
					$open[count($open) - 1][1] = $open[count($open) - 1][1] || $block;
				}
				if ($out !== '') {
					$out = rtrim($out) . "\n" . str_repeat("\t", self::depth($open));
				}
			}
			$out .= $token;
			// A raw element arrives whole, closing tag and all.
			$whole = str_contains($token, '</');
			$break = $block && ($whole || $container || in_array($name, self::VOIDS, true));
			if ($block && ! $whole && ! in_array($name, self::VOIDS, true)) {
				$open[] = [$name, false];
			}
		}

		return rtrim($out) . "\n";
	}

	/** @param list<array{0: string, 1: bool}> $open */
	private static function depth(array $open): int
	{
		// The head and body sit at the margin.
		return count(array_filter($open, static fn (array $element): bool => $element[0] !== 'html'));
	}
}
