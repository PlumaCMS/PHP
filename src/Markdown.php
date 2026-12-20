<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Turns an HTML body into Markdown. What Markdown cannot say, such as a video, a form or a table
 * with merged cells, stays as HTML, which Markdown allows.
 */
final class Markdown
{
	/** Elements that only group others: their content is converted and they are dropped. */
	private const GROUPS = ['div', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main', 'figure', 'figcaption', 'details', 'summary', 'address', 'hgroup'];

	/** Elements that start their own block. */
	private const BLOCKS = [...self::GROUPS, 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'ul', 'ol', 'li', 'pre', 'blockquote', 'hr', 'table', 'dl', 'iframe', 'video', 'audio', 'form', 'svg', 'canvas', 'picture'];

	public static function from(string $html): string
	{
		if (trim($html) === '') {
			return '';
		}
		$document = new DOMDocument();
		$before = libxml_use_internal_errors(true);
		// The declaration makes the parser read UTF-8.
		$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($before);
		$body = $document->getElementsByTagName('body')->item(0);

		return $body === null ? '' : self::blocks($body);
	}

	private static function blocks(DOMNode $parent): string
	{
		$blocks = [];
		$run = '';
		$flush = static function () use (&$blocks, &$run): void {
			// Text and inline elements between blocks make a paragraph of their own.
			if (($text = self::paragraph($run)) !== '') {
				$blocks[] = $text;
			}
			$run = '';
		};
		foreach ($parent->childNodes as $node) {
			if ($node instanceof DOMElement && in_array($node->nodeName, self::BLOCKS, true)) {
				$flush();
				if (($block = self::block($node)) !== '') {
					$blocks[] = $block;
				}
			} else {
				$run .= self::inline($node);
			}
		}
		$flush();

		return implode("\n\n", $blocks);
	}

	private static function block(DOMElement $node): string
	{
		$name = $node->nodeName;
		if (preg_match('/^h([1-6])$/', $name, $level) === 1) {
			$text = str_replace("\n", ' ', self::paragraph(self::children($node)));

			return $text === '' ? '' : str_repeat('#', (int) $level[1]) . ' ' . $text;
		}

		return match (true) {
			$name === 'p' => self::paragraph(self::children($node)),
			$name === 'ul', $name === 'ol' => self::items($node),
			$name === 'pre' => self::code($node),
			$name === 'blockquote' => preg_replace('/^/m', '> ', self::blocks($node)),
			$name === 'hr' => '---',
			$name === 'table' => self::table($node) ?? self::raw($node),
			in_array($name, self::GROUPS, true) => self::blocks($node),
			default => self::raw($node),
		};
	}

	private static function children(DOMNode $node): string
	{
		$text = '';
		foreach ($node->childNodes as $child) {
			$text .= self::inline($child);
		}

		return $text;
	}

	private static function inline(DOMNode $node): string
	{
		if ($node instanceof DOMText) {
			$text = preg_replace('/[ \t\r\n\f]+/', ' ', $node->textContent);

			return preg_replace(['/[\\\\`*\[\]<]/', '/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u'], ['\\\\$0', '\\_'], $text);
		}
		if (! $node instanceof DOMElement) {
			return ''; // comments
		}

		return match ($node->nodeName) {
			'a' => self::link($node),
			'img' => '![' . self::escapeLabel($node->getAttribute('alt')) . '](' . self::url($node->getAttribute('src')) . ')',
			'strong', 'b' => self::wrap(self::children($node), '**'),
			'em', 'i' => self::wrap(self::children($node), '*'),
			'del', 's' => self::wrap(self::children($node), '~~'),
			'code' => self::span($node->textContent),
			// A marker, so that the spaces around it can be collapsed first.
			'br' => "\x01",
			'span', 'small', 'time', 'label', 'font' => self::children($node),
			default => self::raw($node),
		};
	}

	private static function link(DOMElement $node): string
	{
		$text = trim(self::children($node));
		$href = $node->getAttribute('href');

		return $href === '' || $text === '' ? $text : "[{$text}](" . self::url($href) . ')';
	}

	private static function url(string $url): string
	{
		return preg_match('/[\s()<>]/', $url) === 1 ? '<' . str_replace(['<', '>', "\n"], ['%3C', '%3E', ''], $url) . '>' : $url;
	}

	private static function escapeLabel(string $text): string
	{
		return str_replace(['\\', '[', ']'], ['\\\\', '\[', '\]'], $text);
	}

	/** Emphasis marks must touch the words, so the space around them goes outside. */
	private static function wrap(string $text, string $mark): string
	{
		$inner = trim($text);
		if ($inner === '') {
			return $text;
		}

		return (ltrim($text) === $text ? '' : ' ') . $mark . $inner . $mark . (rtrim($text) === $text ? '' : ' ');
	}

	private static function span(string $code): string
	{
		$code = preg_replace('/\s*\n\s*/', ' ', $code);
		$fence = str_repeat('`', self::longestRun($code) + 1);
		$pad = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';

		return $fence . $pad . $code . $pad . $fence;
	}

	private static function code(DOMElement $node): string
	{
		$inner = $node->getElementsByTagName('code')->item(0);
		$classes = ($inner?->getAttribute('class') ?? '') . ' ' . $node->getAttribute('class');
		$language = preg_match('/\b(?:language|lang)-([\w+#-]+)/', $classes, $found) === 1 ? $found[1] : '';
		$code = rtrim($node->textContent, "\n");
		$fence = str_repeat('`', max(3, self::longestRun($code) + 1));

		return "{$fence}{$language}\n{$code}\n{$fence}";
	}

	private static function longestRun(string $code): int
	{
		preg_match_all('/`+/', $code, $runs);

		return $runs[0] === [] ? 0 : max(array_map('strlen', $runs[0]));
	}

	private static function items(DOMElement $list): string
	{
		$ordered = $list->nodeName === 'ol';
		$number = $ordered && $list->hasAttribute('start') ? (int) $list->getAttribute('start') : 1;
		$lines = [];
		foreach ($list->childNodes as $item) {
			if (! $item instanceof DOMElement || $item->nodeName !== 'li') {
				continue;
			}
			$mark = $ordered ? $number++ . '. ' : '- ';
			// A list inside an item follows it directly; other blocks keep their blank line.
			$text = preg_replace('/\n\n(?=(?:- |\d+\. ))/', "\n", self::blocks($item));
			$indent = str_repeat(' ', strlen($mark));
			$lines[] = $mark . preg_replace('/\n(?!\n)/', "\n{$indent}", $text);
		}

		return implode("\n", $lines);
	}

	/** A pipe table, or null if this one has something a pipe table cannot hold. */
	private static function table(DOMElement $table): ?string
	{
		if ($table->getElementsByTagName('table')->length > 0 || $table->getElementsByTagName('caption')->length > 0) {
			return null;
		}
		$rows = [];
		foreach ($table->getElementsByTagName('tr') as $row) {
			$cells = [];
			foreach ($row->childNodes as $cell) {
				if (! $cell instanceof DOMElement) {
					continue;
				}
				if ($cell->hasAttribute('colspan') || $cell->hasAttribute('rowspan')) {
					return null;
				}
				foreach ($cell->getElementsByTagName('*') as $inside) {
					if (in_array($inside->nodeName, self::BLOCKS, true)) {
						return null;
					}
				}
				$cells[] = str_replace(['|', "\n"], ['\|', ' '], self::paragraph(self::children($cell)));
			}
			$rows[] = '| ' . implode(' | ', $cells) . ' |';
		}
		if ($rows === []) {
			return null;
		}
		array_splice($rows, 1, 0, ['|' . str_repeat(' --- |', substr_count(str_replace('\|', '', $rows[0]), '|') - 1)]);

		return implode("\n", $rows);
	}

	private static function raw(DOMElement $node): string
	{
		return trim((string) $node->ownerDocument->saveHTML($node));
	}

	private static function paragraph(string $text): string
	{
		$text = preg_replace(['/ {2,}/', '/ ?\x01 ?/'], [' ', "\\\n"], trim($text, ' '));
		$text = trim($text, " \n");
		// Text that would otherwise start a heading, list or quote is escaped.
		return preg_replace(['/^(\s*)([#>]|[-+](?= ))/m', '/^(\s*\d+)([.)])(?= )/m'], ['$1\\\\$2', '$1\\\\$2'], $text);
	}
}
