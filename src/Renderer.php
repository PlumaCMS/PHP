<?php

declare(strict_types=1);

namespace LWCMS\Engine;

use LWCMS\Engine\Html as H;

/** Renders the standard layout, using the classes in CLASS-SPEC. */
final class Renderer
{
	public function __construct(private readonly Site $site, private readonly string $today)
	{
	}

	public function page(Page $page, int $number = 1): ?string
	{
		if ($page->collection !== null) {
			return $this->listing($page, $number);
		}
		$docs = $page->parent !== null && $this->site->isDocs($page->parent);
		$dated = ! $docs && ($page->type() === 'BlogPosting' || $page->type() === 'Article');
		$content = '<header class="article-header"><h1>' . H::e($page->get('title', '')) . '</h1>'
			. ($page->get('subtitle') ? '<p class="subtitle">' . H::e($page->get('subtitle')) . '</p>' : '')
			. ($dated ? $this->byline($page) : '')
			. ($docs && $page->get('modified') ? '<p class="meta">Updated ' . $this->time($page->get('modified')) . '</p>' : '')
			. '</header><div class="article-body">' . $this->body($page) . '</div>' . $this->terms($page);
		$main = $docs
			? '<div class="container with-sidebar">' . $this->sidebar($page->parent, $page) . '<article class="article">' . $content . $this->pager($page) . '</article></div>'
			: '<article class="article"><div class="container">' . $content . '</div></article>';

		return $this->document($page, $main);
	}

	public function notFound(): string
	{
		$page = new Page('/404', ['title' => 'Page not found', 'index' => false], '.', 'WebPage');
		$main = '<section class="section"><div class="container"><h1>Page not found</h1>'
			. '<p><a href="' . H::url($this->site->href('/')) . '">Go to the home page</a></p></div></section>';

		return $this->document($page, $main, canonical: false);
	}

	private function listing(Page $page, int $number): ?string
	{
		$articles = array_values($page->term === null
			? $this->site->articles($page->collection, $this->today)
			: $this->site->tagged($page->collection, $page->term[0], $page->term[1], $this->today));
		$docs = $this->site->isDocs($page->collection);
		$size = $docs ? max(1, count($articles)) : ($this->site->collections()[$page->collection]['pageSize'] ?? 10);
		$pages = max(1, (int) ceil(count($articles) / $size));
		if ($number < 1 || $number > $pages) {
			return null;
		}
		$main = '<section class="section"><h1>' . H::e($page->get('title', '')) . '</h1>'
			. ($page->term === null ? '' : '<p class="meta">' . H::e($this->site->taxonomies()[$page->term[0]]['title']) . ' · <a href="'
				. H::url($this->site->href($this->site->collections()[$page->collection]['path'])) . '">'
				. H::e($this->site->collections()[$page->collection]['title']) . '</a></p>')
			. ($page->get('description') ? '<p class="lead">' . H::e($page->get('description')) . '</p>' : '')
			. '<div class="collection">';
		foreach (array_slice($articles, ($number - 1) * $size, $size) as $article) {
			$main .= '<article class="collection-item"><h2><a href="' . H::url($this->site->href($article->path)) . '">'
				. H::e($article->get('title', '')) . '</a></h2>' . ($docs ? '' : $this->byline($article))
				. ($article->get('summary') ? '<p>' . H::e($article->get('summary')) . '</p>' : '') . '</article>';
		}
		$main .= $articles === [] ? '<p class="meta">No articles yet.</p>' : '';
		$main .= '</div>';
		if ($pages > 1) {
			$main .= '<nav class="pagination" aria-label="Pagination"><ul>';
			for ($n = 1; $n <= $pages; $n++) {
				$main .= '<li><a href="' . H::url($this->site->href($this->numbered($page->path, $n))) . '"'
					. ($n === $number ? ' aria-current="page"' : '') . '>' . $n . '</a></li>';
			}
			$main .= '</ul></nav>';
		}

		$main .= '</section>';
		$main = $docs
			? '<div class="container with-sidebar">' . $this->sidebar($page->collection, $page) . $main . '</div>'
			: '<div class="container">' . $main . '</div>';

		return $this->document($page, $main, number: $number);
	}

	/** Every public article of a docs collection, grouped if the collection asks for it. */
	private function sidebar(string $collection, Page $current): string
	{
		$settings = $this->site->collections()[$collection];
		$html = '<nav class="sidebar" aria-label="' . H::e($settings['title']) . '">';
		foreach ($this->site->grouped($collection, $this->site->articles($collection, $this->today)) as $term => $articles) {
			if ((string) $term !== '') {
				$html .= '<p>' . H::e($this->site->label($settings['groupBy'], (string) $term) ?? (string) $term) . '</p>';
			}
			$html .= '<ul>';
			foreach ($articles as $article) {
				$html .= '<li><a href="' . H::url($this->site->href($article->path)) . '"'
					. ($article->path === $current->path ? ' aria-current="page"' : '') . '>' . H::e($article->get('title', '')) . '</a></li>';
			}
			$html .= '</ul>';
		}

		return $html . '</nav>';
	}

	private function pager(Page $page): string
	{
		$articles = array_values($this->site->articles($page->parent, $this->today));
		$at = array_search($page->path, array_column($articles, 'path'), true);
		$html = '';
		foreach (['prev' => ['Previous', -1], 'next' => ['Next', 1]] as $rel => [$word, $step]) {
			if ($at !== false && ($other = $articles[$at + $step] ?? null) !== null) {
				$html .= '<a rel="' . $rel . '" href="' . H::url($this->site->href($other->path)) . '">' . $word . ': ' . H::e($other->get('title', '')) . '</a>';
			}
		}

		return $html === '' ? '' : '<nav class="pager" aria-label="Previous and next">' . $html . '</nav>';
	}

	private function time(string $date): string
	{
		return '<time datetime="' . H::e($date) . '">' . H::e(date('F j, Y', strtotime($date))) . '</time>';
	}

	/** Links to the term pages of an article. */
	private function terms(Page $page): string
	{
		$html = '';
		foreach ($this->termsOf($page) as $taxonomy => $terms) {
			$links = [];
			foreach ($terms as $term => $label) {
				$url = $this->site->termUrl($page->parent, $taxonomy, $term);
				$links[] = '<a href="' . H::url($this->site->href($url)) . '">' . H::e($label) . '</a>';
			}
			$html .= '<p>' . H::e($this->site->taxonomies()[$taxonomy]['title']) . ': ' . implode(', ', $links) . '</p>';
		}

		return $html === '' ? '' : '<footer class="terms">' . $html . '</footer>';
	}

	/** @return array<string, array<string, string>> Declared terms, as taxonomy => slug => label. */
	private function termsOf(Page $page): array
	{
		$found = [];
		if ($page->parent !== null) {
			foreach ($this->site->taxonomiesOf($page->parent) as $taxonomy) {
				foreach ($page->get('terms', [])[$taxonomy] ?? [] as $term) {
					if (($label = $this->site->label($taxonomy, $term)) !== null) {
						$found[$taxonomy][$term] = $label;
					}
				}
			}
		}

		return $found;
	}

	private function numbered(string $path, int $number): string
	{
		return $number === 1 ? $path : $path . '?page=' . $number;
	}

	private function byline(Page $page): string
	{
		$parts = [];
		if ($date = $page->get('published')) {
			$parts[] = $this->time($date);
		}
		if ($name = ($page->get('author') ?? $this->site->get('author'))['name'] ?? null) {
			$parts[] = '<span>' . H::e($name) . '</span>';
		}

		return $parts === [] ? '' : '<p class="meta">' . implode(' · ', $parts) . '</p>';
	}

	/** Bodies are trusted author HTML (OUT-2). Only site-relative URLs are rewritten. */
	private function body(Page $page): string
	{
		$base = $this->site->basePath();
		$body = $this->site->body($page);

		return $base === '' ? $body : preg_replace_callback(
			'#(\s(?:href|src|poster)\s*=\s*["\'])/(?!/)#i',
			static fn(array $m) => $m[1] . H::e($base) . '/',
			$body,
		);
	}

	private function document(Page $page, string $main, bool $canonical = true, int $number = 1): string
	{
		$site = $this->site;
		$name = $site->get('name', '');
		$section = $page->term === null ? '' : ' — ' . $site->collections()[$page->collection]['title'];
		$title = $page->path === '/' ? $name : $page->get('title', '') . $section . ' — ' . $name;
		$description = $page->get('description') ?? $page->get('summary') ?? $site->get('description', '');
		$url = $page->get('canonical') ?? $site->absolute($this->numbered($page->path, $number));
		$image = $page->get('image') ?? $site->get('image');
		$article = in_array($page->type(), ['Article', 'BlogPosting'], true);

		$head = '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . H::e($title) . '</title>' . $this->meta('name', 'description', $description)
			. ($page->get('index', true) ? '' : $this->meta('name', 'robots', 'noindex'))
			. ($canonical ? '<link rel="canonical" href="' . H::url($url) . '">' . $this->meta('property', 'og:url', $url) : '')
			. $this->meta('property', 'og:title', $page->get('title', ''))
			. $this->meta('property', 'og:description', $description)
			. $this->meta('property', 'og:site_name', $name)
			. $this->meta('property', 'og:type', $article ? 'article' : 'website')
			. $this->meta('name', 'twitter:card', $image ? 'summary_large_image' : 'summary');
		if ($image) {
			$head .= $this->meta('property', 'og:image', $site->absolute($image['src']))
				. $this->meta('property', 'og:image:alt', $image['alt'] ?? '');
		}
		if ($color = $site->get('themeColor')) {
			$head .= $this->meta('name', 'theme-color', $color);
		}
		foreach ($site->get('icons', []) as $icon) {
			$head .= '<link rel="' . H::e($icon['rel'] ?? 'icon') . '" href="' . H::url($site->href($icon['src'])) . '">';
		}
		foreach ([...$site->get('styles', []), ...$page->get('styles', [])] as $style) {
			$head .= '<link rel="stylesheet" href="' . H::url($site->href($style)) . '">';
		}
		foreach ($page->get('scripts', []) as $script) {
			$head .= '<script src="' . H::url($site->href($script)) . '" defer></script>';
		}
		if ($article) {
			$data = array_filter([
				'@context' => 'https://schema.org', '@type' => $page->type(), 'headline' => $page->get('title'),
				'description' => $description, 'datePublished' => $page->get('published'),
				'dateModified' => $page->get('modified'), 'url' => $url,
				'keywords' => implode(', ', array_merge([], ...array_values(array_map('array_values', $this->termsOf($page))))),
				'image' => $image ? $site->absolute($image['src']) : null,
				'author' => ($author = $page->get('author') ?? $site->get('author')) ? ['@type' => 'Person'] + $author : null,
			]);
			$head .= '<script type="application/ld+json">'
				. json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
				. '</script>';
		}

		$footer = '';
		foreach ($site->get('footer', []) as $group) {
			$footer .= '<nav aria-label="' . H::e($group['label']) . '"><p>' . H::e($group['label']) . '</p>' . $this->links($group['links'], $page) . '</nav>';
		}
		$navigation = $site->get('navigation', []);

		return "<!doctype html>\n<html lang=\"" . H::e($page->get('language') ?? $site->get('language', 'en')) . '">'
			. "<head>{$head}</head>\n<body class=\"site\"" . $this->marks($page) . "><a class=\"skip-link\" href=\"#main\">Skip to content</a>"
			. '<header class="site-header"><div class="container"><a class="site-brand" href="' . H::url($site->href('/')) . '">' . H::e($name) . '</a>'
			. ($navigation ? '<nav class="site-nav" aria-label="Main">' . $this->links($navigation, $page) . '</nav>' : '')
			. "</div></header>\n<main class=\"site-main\" id=\"main\">{$main}</main>\n"
			. '<footer class="site-footer"><div class="container">' . $footer . '</div></footer></body></html>' . "\n";
	}

	/** Lets a theme tell collections and layouts apart. */
	private function marks(Page $page): string
	{
		$id = $page->collection ?? $page->parent;

		return $id === null ? '' : ' data-collection="' . H::e((string) $id) . '" data-layout="' . ($this->site->isDocs($id) ? 'docs' : 'blog') . '"';
	}

	private function meta(string $kind, string $key, string $value): string
	{
		return '<meta ' . $kind . '="' . $key . '" content="' . H::e($value) . '">';
	}

	/** @param list<array{href: string, label?: string}> $links */
	private function links(array $links, Page $current): string
	{
		$html = '<ul>';
		foreach ($links as $link) {
			$active = Site::normalize($link['href']) === Site::normalize($current->path);
			$html .= '<li><a href="' . H::url($this->site->href($link['href'])) . '"'
				. ($active ? ' aria-current="page"' : '') . '>'
				. H::e($link['label'] ?? $this->site->titleOf($link['href']) ?? $link['href']) . '</a></li>';
		}

		return $html . '</ul>';
	}
}
