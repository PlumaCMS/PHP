<?php

declare(strict_types=1);

namespace LWCMS\Engine;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** A site loaded from site.json and its collection indexes. Run `lw validate` for full checks. */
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
		$url = $urlOverride ?: ($data['url'] ?? '');
		if (! is_string($url) || ! preg_match('#^https?://[^?\#]+$#', $url)) {
			throw new RuntimeException('site.url must be an http or https URL');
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

	/** @return array<string, array<string, mixed>> */
	public function collections(): array
	{
		return $this->get('collections', []);
	}

	/** @return array<string, Page> Public articles of a collection, newest first. */
	public function articles(string $id, string $today): array
	{
		$collection = $this->collections()[$id];
		$index = $collection['index'];
		$articles = [];
		foreach (self::json($this->root, $index) as $slug => $entry) {
			$page = new Page(
				rtrim($collection['path'], '/') . '/' . $slug,
				$entry,
				dirname($index),
				$collection['type'] ?? 'BlogPosting',
			);
			if ($page->isPublic($today)) {
				$articles[$page->path] = $page;
			}
		}
		uasort($articles, static fn(Page $a, Page $b) => strcmp($b->get('published', ''), $a->get('published', '')));

		return $articles;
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
				foreach ($this->articles($id, $today) as $url => $article) {
					if (self::normalize($url) === $wanted) {
						return $article;
					}
				}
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

	/** The title a link label inherits. */
	public function titleOf(string $href): ?string
	{
		$wanted = self::normalize($href);
		foreach ($this->get('pages', []) as $url => $entry) {
			if (self::normalize($url) === $wanted) {
				return $entry['title'];
			}
		}
		foreach ($this->collections() as $collection) {
			if (self::normalize($collection['path']) === $wanted) {
				return $collection['title'];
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
