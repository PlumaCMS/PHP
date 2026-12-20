<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/**
 * A page, article or listing as Markdown or JSON (AI-SPEC.md). Only what the HTML page shows is
 * included: the content and its details, not the header, footer, widgets or hooks.
 */
final class Export
{
	public const TYPES = ['md' => 'text/markdown', 'json' => 'application/json'];

	public function __construct(private readonly Site $site, private readonly string $today)
	{
	}

	public function render(Page $page, string $format, int $number = 1): string
	{
		$data = $page->collection === null ? $this->entry($page) : $this->listing($page, $format, $number);
		if ($format === 'json') {
			return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
		}

		return $page->collection === null ? $this->document($data) : $this->index($data, $page->collection);
	}

	/** @return array<string, mixed> */
	private function entry(Page $page): array
	{
		$author = $page->get('author') ?? $this->site->get('author');
		if (isset($author['url'])) {
			$author['url'] = $this->absolute($author['url']);
		}
		$image = $page->get('image');
		if (isset($image['src'])) {
			$image['src'] = $this->absolute($image['src']);
		}
		$terms = [];
		foreach ($this->site->termsOf($page) as $taxonomy => $found) {
			foreach ($found as $slug => $label) {
				$terms[$taxonomy][] = ['slug' => (string) $slug, 'label' => $label,
					'url' => $this->site->absolute($this->site->termUrl($page->parent, $taxonomy, (string) $slug))];
			}
		}

		return array_filter([
			'url' => $page->get('canonical') ?? $this->site->absolute($page->path),
			'type' => $page->type(),
			'title' => $page->get('title'),
			'subtitle' => $page->get('subtitle'),
			'summary' => $page->get('summary'),
			'description' => $page->get('description'),
			'language' => $page->get('language') ?? $this->site->get('language'),
			'published' => $page->get('published'),
			'modified' => $page->get('modified'),
			'author' => $author,
			'image' => $image,
			'terms' => $terms,
			'html' => $this->body($page),
		], static fn(mixed $value): bool => $value !== null && $value !== [] && $value !== '');
	}

	/** The public, indexable articles on one page of a listing, as the HTML page has them (PAG-9). */
	private function listing(Page $page, string $format, int $number): array
	{
		$collection = $this->site->collections()[$page->collection];
		$articles = $this->site->articles($page->collection, $this->today);
		$pages = $this->site->pageCount($page, $this->today);
		if (! $this->site->isDocs($page->collection)) {
			$size = $this->site->pageSize($page->collection);
			$articles = array_slice($articles, ($number - 1) * $size, $size);
		}
		$link = fn(int $n): string => $this->site->absolute(Site::formatUrl(Site::pageUrl($collection['path'], $n), $format));
		$items = [];
		foreach ($articles as $article) {
			if (! $article->get('index', true)) {
				continue;
			}
			$item = [
				'url' => $this->site->absolute($article->path),
				'title' => $article->get('title'),
				'subtitle' => $article->get('subtitle'),
				'summary' => $article->get('summary'),
				'published' => $article->get('published'),
				'modified' => $article->get('modified'),
			];
			foreach (['md' => 'markdown', 'json' => 'json'] as $other => $key) {
				if (in_array($other, $this->site->formats($article), true)) {
					$item[$key] = $this->site->absolute(Site::formatUrl($article->path, $other));
				}
			}
			$items[] = array_filter($item, static fn(mixed $value): bool => $value !== null && $value !== '');
		}

		return array_filter([
			'url' => $this->site->absolute(Site::pageUrl($collection['path'], $number)),
			'title' => $collection['title'],
			'description' => $collection['description'] ?? null,
			'language' => $this->site->get('language'),
		]) + array_filter([
			'page' => $pages > 1 ? $number : null,
			'pages' => $pages > 1 ? $pages : null,
			'previous' => $number > 1 ? $link($number - 1) : null,
			'next' => $number < $pages ? $link($number + 1) : null,
		]) + ['items' => $items];
	}

	/** @param array<string, mixed> $data */
	private function document(array $data): string
	{
		$fields = ['title' => $data['title'] ?? '', 'url' => $data['url']];
		foreach (['description', 'published', 'modified'] as $key) {
			if (isset($data[$key])) {
				$fields[$key] = $data[$key];
			}
		}
		if (isset($data['author']['name'])) {
			$fields['author'] = $data['author']['name'];
		}
		$text = $this->front($fields) . '# ' . $this->plain($data['title'] ?? '') . "\n\n";
		if (isset($data['subtitle'])) {
			$text .= '*' . $this->plain($data['subtitle']) . "*\n\n";
		}

		return $text . Markdown::from($data['html'] ?? '') . "\n";
	}

	/** @param array<string, mixed> $data */
	private function index(array $data, string $collection): string
	{
		$text = $this->front(array_intersect_key($data, ['title' => 1, 'url' => 1, 'description' => 1]))
			. '# ' . $this->plain($data['title']) . "\n";
		if (isset($data['description'])) {
			$text .= "\n" . $this->plain($data['description']) . "\n";
		}
		$items = array_column($data['items'], null, 'url');
		$by = $this->site->collections()[$collection]['groupBy'] ?? '';
		foreach ($this->site->grouped($collection, $this->site->articles($collection, $this->today)) as $term => $articles) {
			$lines = '';
			foreach ($articles as $article) {
				if (($item = $items[$this->site->absolute($article->path)] ?? null) !== null) {
					$lines .= '- [' . $this->plain($item['title']) . '](' . ($item['markdown'] ?? $item['url']) . ')'
						. (isset($item['published']) ? ' (' . $item['published'] . ')' : '')
						. (isset($item['summary']) ? ': ' . $this->plain($item['summary']) : '') . "\n";
				}
			}
			if ($lines !== '') {
				$text .= ((string) $term === '' ? '' : "\n## " . $this->plain($this->site->label($by, (string) $term) ?? (string) $term) . "\n") . "\n" . $lines;
			}
		}

		foreach (['previous', 'next'] as $key) {
			if (isset($data[$key])) {
				$text .= "\n[" . $this->plain($this->site->get('labels', [])[$key] ?? ucfirst($key)) . "]({$data[$key]})\n";
			}
		}

		return $text;
	}

	/** @param array<string, string> $fields */
	private function front(array $fields): string
	{
		$text = "---\n";
		foreach ($fields as $key => $value) {
			// A JSON string is also a YAML string.
			$text .= $key . ': ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
		}

		return $text . "---\n\n";
	}

	/** A value from JSON, safe to put in Markdown. */
	private function plain(string $text): string
	{
		return preg_replace('/[\\\\`*_\[\]<]/', '\\\\$0', str_replace("\n", ' ', $text));
	}

	private function absolute(string $url): string
	{
		return str_starts_with($url, '/') && ! str_starts_with($url, '//') ? $this->site->absolute($url) : $url;
	}

	/** The body as the page shows it, with addresses that work from anywhere. */
	private function body(Page $page): string
	{
		$html = str_replace('<pluma-year></pluma-year>', substr($this->today, 0, 4), $this->site->body($page));
		$html = preg_replace(Forms::ELEMENT, '', $html);

		return trim(preg_replace_callback(
			'#(\s(?:href|src|poster)\s*=\s*["\'])/(?!/)#i',
			fn(array $m): string => $m[1] . Html::e($this->site->url),
			$html,
		));
	}
}
