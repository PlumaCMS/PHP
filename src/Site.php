<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** A site loaded from site.json and its collection indexes. Run `pluma validate` for full checks. */
final class Site
{
	public const SPEC = '0.1';

	/** @param array<string, mixed> $data */
	private function __construct(
		public readonly string $root,
		private readonly array $data,
		public readonly string $url,
	) {
	}

	public static function load(string $dir, ?string $urlOverride = null): self
	{
		$root = realpath($dir);
		if ($root === false) {
			throw new RuntimeException("Site directory not found: {$dir}");
		}
		$data = self::json($root, 'site.json');
		if (($data['specVersion'] ?? null) !== self::SPEC) {
			throw new RuntimeException('This engine supports specVersion ' . self::SPEC);
		}
		if (array_key_exists('url', $data)) {
			throw new RuntimeException('site.json must not have a url. Set PLUMA_SITE_URL in .env instead.');
		}
		$url = (string) ($urlOverride ?: Env::load($root . '/.env')->get('PLUMA_SITE_URL'));
		if ($url === '') {
			throw new RuntimeException('The site has no address. Set PLUMA_SITE_URL in .env, for example PLUMA_SITE_URL=https://example.com/');
		}
		if (! preg_match('#^https?://[^?\#]+$#', $url)) {
			throw new RuntimeException('PLUMA_SITE_URL must be an http or https URL');
		}

		return new self($root, $data, rtrim($url, '/') . '/');
	}

	public function get(string $key, mixed $default = null): mixed
	{
		return $this->data[$key] ?? $default;
	}

	/** The current date in site.timezone, never the server's own zone. */
	public function today(?DateTimeImmutable $now = null): string
	{
		$zone = new DateTimeZone($this->get('timezone', 'UTC'));

		return ($now ?? new DateTimeImmutable())->setTimezone($zone)->format('Y-m-d');
	}

	/** How dates are written: the collection's setting, else the site's, else December 20, 2026 (COL-17). */
	public function dateFormat(?string $collection = null): string
	{
		return ($collection === null ? null : $this->collections()[$collection]['dateFormat'] ?? null) ?? $this->get('dateFormat') ?? Dates::DEFAULT;
	}

	/** @return array<string, array<string, mixed>> */
	public function collections(): array
	{
		return $this->get('collections', []);
	}

	/** @var array<string, array<string, Page>> Articles already read in this request. */
	private array $read = [];

	/** @return array<string, Page> Public articles of a collection, in its layout's order. */
	public function articles(string $id, string $today): array
	{
		// An index is read and sorted once, however often a page needs it.
		return $this->read["{$id} {$today}"] ??= $this->readArticles($id, $today);
	}

	/** @return array<string, Page> */
	private function readArticles(string $id, string $today): array
	{
		$collection = $this->collections()[$id];
		$index = $collection['index'];
		$articles = [];
		foreach (self::json($this->root, $index) as $slug => $entry) {
			$page = new Page(
				rtrim($collection['path'], '/') . '/' . $slug,
				$entry,
				dirname($index),
				$collection['type'] ?? ($this->isDocs($id) ? 'Article' : 'BlogPosting'),
				parent: $id,
			);
			if ($page->isPublic($today)) {
				$articles[$page->path] = $page;
			}
		}
		if (! $this->isDocs($id)) {
			uasort($articles, static fn(Page $a, Page $b) => strcmp($b->get('published', ''), $a->get('published', '')));

			return $articles;
		}
		// Paths differ only by slug within a collection, so they break ties.
		uasort($articles, static fn(Page $a, Page $b) => [$a->get('order', 0), $a->path] <=> [$b->get('order', 0), $b->path]);

		return array_merge([], ...array_values($this->grouped($id, $articles)));
	}

	public function isDocs(string $collection): bool
	{
		return ($this->collections()[$collection]['layout'] ?? 'blog') === 'docs';
	}

	/**
	 * Splits ordered articles by the groupBy term. Ungrouped ones ('') come first, then
	 * groups in the order their first article appears.
	 *
	 * @param array<string, Page> $articles
	 * @return array<string, array<string, Page>>
	 */
	public function grouped(string $collection, array $articles): array
	{
		$by = $this->collections()[$collection]['groupBy'] ?? null;
		$groups = ['' => []];
		foreach ($articles as $path => $article) {
			$term = $by === null ? '' : (string) ($article->get('terms', [])[$by][0] ?? '');
			$groups[$term][$path] = $article;
		}

		return array_filter($groups);
	}

	/** The URL of page N of a listing; page 1 is the listing itself. */
	public static function pageUrl(string $path, int $number): string
	{
		return $number <= 1 ? $path : rtrim($path, '/') . '/page/' . $number . '/';
	}

	public function pageSize(string $collection): int
	{
		return $this->collections()[$collection]['pageSize'] ?? 10;
	}

	/** Markdown and JSON have their own page size, for docs collections too (PAG-9). */
	public function formatPageSize(string $collection): int
	{
		return $this->collections()[$collection]['formatPageSize'] ?? 100;
	}

	public function formatPageCount(string $collection, string $today): int
	{
		return max(1, (int) ceil(count($this->articles($collection, $today)) / $this->formatPageSize($collection)));
	}

	/** How many pages a listing or term page has (PAG-2). */
	public function pageCount(Page $listing, string $today): int
	{
		$id = (string) $listing->collection;
		$count = count($listing->term === null ? $this->articles($id, $today) : $this->tagged($id, $listing->term[0], $listing->term[1], $today));

		return $this->isDocs($id) ? 1 : max(1, (int) ceil($count / $this->pageSize($id)));
	}

	/** Finds the public page, collection listing or article at a URL path. */
	public function find(string $path, string $today): ?Page
	{
		$wanted = self::normalize($path);
		foreach ($this->get('pages', []) as $url => $entry) {
			if (self::normalize($url) === $wanted) {
				$page = new Page($url, $entry, '.', 'WebPage');

				return $page->isPublic($today) ? $page : null;
			}
		}
		foreach ($this->collections() as $id => $collection) {
			if (self::normalize($collection['path']) === $wanted) {
				$entry = array_intersect_key($collection, ['title' => 1, 'description' => 1]);

				return new Page($collection['path'], $entry, '.', 'CollectionPage', $id);
			}
			if (str_starts_with($wanted, rtrim(self::normalize($collection['path']), '/') . '/')) {
				$rest = explode('/', substr($wanted, strlen(rtrim(self::normalize($collection['path']), '/')) + 1));
				if (count($rest) === 2 && $this->hasTermPage($id, $rest[0], $rest[1], $today)) {
					return new Page(
						$this->termUrl($id, $rest[0], $rest[1]),
						array_filter(['title' => $this->label($rest[0], $rest[1]), 'description' => $this->termDescription($rest[0], $rest[1])]),
						'.',
						'CollectionPage',
						$id,
						[$rest[0], $rest[1]],
					);
				}
				foreach ($this->articles($id, $today) as $url => $article) {
					if (self::normalize($url) === $wanted) {
						return $article;
					}
				}
			}
		}

		return null;
	}

	/** @return array<string, array{title: string, terms: array<string, string>}> */
	public function taxonomies(): array
	{
		return array_map(static function (array $taxonomy): array {
			$taxonomy['terms'] = array_map(static fn(string|array $term) => is_array($term) ? $term['label'] : $term, $taxonomy['terms'] ?? []);

			return $taxonomy;
		}, $this->get('taxonomies', []));
	}

	public function termDescription(string $taxonomy, string $term): ?string
	{
		$declared = $this->get('taxonomies', [])[$taxonomy]['terms'][$term] ?? null;

		return is_array($declared) ? $declared['description'] : null;
	}

	/** @return list<string> */
	public function taxonomiesOf(string $collection): array
	{
		return $this->collections()[$collection]['taxonomies'] ?? [];
	}

	public function label(string $taxonomy, string $term): ?string
	{
		return $this->taxonomies()[$taxonomy]['terms'][$term] ?? null;
	}

	public function termUrl(string $collection, string $taxonomy, string $term): string
	{
		return rtrim($this->collections()[$collection]['path'], '/') . "/{$taxonomy}/{$term}/";
	}

	/** @return array<string, Page> Public articles with a term, newest first. */
	public function tagged(string $collection, string $taxonomy, string $term, string $today): array
	{
		return array_filter(
			$this->articles($collection, $today),
			static fn(Page $a) => in_array($term, $a->get('terms', [])[$taxonomy] ?? [], true),
		);
	}

	public function hasTermPage(string $collection, string $taxonomy, string $term, string $today): bool
	{
		return in_array($taxonomy, $this->taxonomiesOf($collection), true)
			&& $this->label($taxonomy, $term) !== null
			&& $this->tagged($collection, $taxonomy, $term, $today) !== [];
	}

	/** The term whose slug or label matches, ignoring case. */
	public function matchTerm(string $taxonomy, string $value): ?string
	{
		$wanted = mb_strtolower($value);
		foreach ($this->taxonomies()[$taxonomy]['terms'] ?? [] as $slug => $label) {
			if ($wanted === (string) $slug || $wanted === mb_strtolower($label)) {
				return (string) $slug;
			}
		}

		return null;
	}

	/** The HTML body of a page, read only from inside content/. */
	public function body(Page $page): string
	{
		$source = $page->get('source', '');
		if (! str_ends_with($source, '.html')) {
			throw new RuntimeException("Unsupported body format: {$source}");
		}

		return self::read($this->root, $page->directory . '/' . $source, 'content');
	}

	/** A hero, widget or article fragment, read only from inside content/. */
	public function fragment(string $source): string
	{
		return self::read($this->root, $source, 'content');
	}

	/** @return list<string> The fragments an article shows under a key, its own or else its collection's (LAY-19). */
	public function hooks(Page $page, string $key): array
	{
		return $page->parent === null ? [] : array_values((array) ($page->get($key) ?? $this->collections()[$page->parent][$key] ?? []));
	}

	/**
	 * The formats besides HTML a page is offered in (AIX-6): its own setting, else its
	 * collection's, else the site's. Term pages and pages kept out of search have none.
	 *
	 * @return list<string>
	 */
	public function formats(Page $page): array
	{
		if ($page->term !== null || ! $page->get('index', true)) {
			return [];
		}
		$id = $page->collection ?? $page->parent;
		$own = $page->collection === null ? $page->get('formats') : null;

		return array_values(array_intersect(
			$own ?? ($id === null ? null : $this->collections()[$id]['formats'] ?? null) ?? $this->get('formats', []),
			array_keys(Export::TYPES),
		));
	}

	/** The address of a page in another format: its own, followed by the extension. */
	public static function formatUrl(string $path, string $format): string
	{
		$path = rtrim($path, '/');

		return ($path === '' ? '/index' : $path) . '.' . $format;
	}

	/** @return array<string, array<string, string>> Declared terms of an article, as taxonomy => slug => label. */
	public function termsOf(Page $page): array
	{
		$found = [];
		if ($page->parent !== null) {
			foreach ($this->taxonomiesOf($page->parent) as $taxonomy) {
				foreach ($page->get('terms', [])[$taxonomy] ?? [] as $term) {
					if (($label = $this->label($taxonomy, $term)) !== null) {
						$found[$taxonomy][$term] = $label;
					}
				}
			}
		}

		return $found;
	}

	/** The title a link label inherits. */
	public function titleOf(string $href): ?string
	{
		$wanted = self::normalize($href);
		foreach ($this->get('pages', []) as $url => $entry) {
			if (self::normalize($url) === $wanted) {
				return $entry['title'];
			}
		}
		foreach ($this->collections() as $id => $collection) {
			if (self::normalize($collection['path']) === $wanted) {
				return $collection['title'];
			}
			foreach ($this->taxonomiesOf($id) as $taxonomy) {
				foreach ($this->taxonomies()[$taxonomy]['terms'] ?? [] as $slug => $label) {
					if (self::normalize($this->termUrl($id, $taxonomy, (string) $slug)) === $wanted) {
						return $label;
					}
				}
			}
		}

		return null;
	}

	/** Turns a site-relative URL into one that works under site.url, even in a subdirectory. */
	public function href(string $url): string
	{
		if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
			return $url;
		}

		return $this->basePath() . $url;
	}

	public function absolute(string $url): string
	{
		return str_starts_with($url, '/') ? rtrim($this->url, '/') . $url : $url;
	}

	/** The path part of site.url, without a trailing slash. */
	public function basePath(): string
	{
		return rtrim((string) parse_url($this->url, PHP_URL_PATH), '/');
	}

	public static function normalize(string $path): string
	{
		$trimmed = rtrim($path, '/');

		return $trimmed === '' ? '/' : $trimmed;
	}

	/** @return array<string, mixed> */
	private static function json(string $root, string $file): array
	{
		$data = json_decode(self::read($root, $file), true, 64, JSON_THROW_ON_ERROR);
		if (! is_array($data)) {
			throw new RuntimeException("{$file} must hold a JSON object");
		}

		return $data;
	}

	private static function read(string $root, string $file, string $within = ''): string
	{
		$full = realpath($root . '/' . $file);
		$limit = $root . ($within === '' ? '' : '/' . $within) . '/';
		if ($full === false || ! str_starts_with($full, $limit) || ! is_file($full)) {
			throw new RuntimeException("File not found or outside the allowed directory: {$file}");
		}

		return (string) file_get_contents($full);
	}
}
