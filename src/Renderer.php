<?php

declare(strict_types=1);

namespace LWCMS\Engine;

use LWCMS\Engine\Html as H;

/** Renders the standard layout. Class names are provisional until CLASS-SPEC is written. */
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
		$article = $page->type() === 'BlogPosting' || $page->type() === 'Article';
		$main = '<article class="article"><div class="container"><header class="article-header">'
			. '<h1 class="heading">' . H::e($page->get('title', '')) . '</h1>'
			. ($page->get('subtitle') ? '<p class="subtitle">' . H::e($page->get('subtitle')) . '</p>' : '')
			. ($article ? $this->byline($page) : '')
			. '</header><div class="article-body">' . $this->body($page) . '</div></div></article>';

		return $this->document($page, $main);
	}

	public function notFound(): string
	{
		$page = new Page('/404', ['title' => 'Page not found', 'index' => false], '.', 'WebPage');
		$main = '<section class="section"><div class="container"><h1 class="heading">Page not found</h1>'
			. '<p><a href="' . H::url($this->site->href('/')) . '">Go to the home page</a></p></div></section>';

		return $this->document($page, $main, canonical: false);
	}

	private function listing(Page $page, int $number): ?string
	{
		$articles = array_values($this->site->articles($page->collection, $this->today));
		$size = $this->site->collections()[$page->collection]['pageSize'] ?? 10;
		$pages = max(1, (int) ceil(count($articles) / $size));
		if ($number < 1 || $number > $pages) {
			return null;
		}
		$main = '<section class="section"><div class="container"><h1 class="heading">' . H::e($page->get('title', '')) . '</h1>'
			. ($page->get('description') ? '<p class="lead">' . H::e($page->get('description')) . '</p>' : '')
			. '<div class="collection">';
		foreach (array_slice($articles, ($number - 1) * $size, $size) as $article) {
			$main .= '<article class="collection-item"><h2 class="heading"><a href="' . H::url($this->site->href($article->path)) . '">'
				. H::e($article->get('title', '')) . '</a></h2>' . $this->byline($article)
				. ($article->get('summary') ? '<p>' . H::e($article->get('summary')) . '</p>' : '') . '</article>';
		}
		$main .= $articles === [] ? '<p class="muted">No articles yet.</p>' : '';
		$main .= '</div>';
		if ($pages > 1) {
			$main .= '<nav class="pagination" aria-label="Pagination"><ul>';
			for ($n = 1; $n <= $pages; $n++) {
				$main .= '<li><a href="' . H::url($this->site->href($this->numbered($page->path, $n))) . '"'
					. ($n === $number ? ' aria-current="page"' : '') . '>' . $n . '</a></li>';
			}
			$main .= '</ul></nav>';
		}

		return $this->document($page, $main . '</div></section>', number: $number);
	}

	private function numbered(string $path, int $number): string
	{
		return $number === 1 ? $path : $path . '?page=' . $number;
	}

	private function byline(Page $page): string
	{
		$parts = [];
		if ($date = $page->get('published')) {
			$parts[] = '<time datetime="' . H::e($date) . '">' . H::e(date('F j, Y', strtotime($date))) . '</time>';
		}
		if ($name = ($page->get('author') ?? $this->site->get('author'))['name'] ?? null) {
			$parts[] = '<span>' . H::e($name) . '</span>';
		}

		return $parts === [] ? '' : '<p class="muted">' . implode(' · ', $parts) . '</p>';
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
		$title = $page->path === '/' ? $name : $page->get('title', '') . ' — ' . $name;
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
		foreach ($page->get('styles', []) as $style) {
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
			. "<head>{$head}</head>\n<body class=\"site\"><a class=\"skip-link\" href=\"#main\">Skip to content</a>"
			. '<header class="site-header"><div class="container"><a class="site-brand" href="' . H::url($site->href('/')) . '">' . H::e($name) . '</a>'
			. ($navigation ? '<nav class="site-nav" aria-label="Main">' . $this->links($navigation, $page) . '</nav>' : '')
			. "</div></header>\n<main class=\"site-main\" id=\"main\">{$main}</main>\n"
			. '<footer class="site-footer"><div class="container">' . $footer . '</div></footer></body></html>' . "\n";
	}

	private function meta(string $kind, string $key, string $value): string
	{
		return '<meta ' . $kind . '="' . $key . '" content="' . H::e($value) . '">';
	}

	/** @param list<array{href: string, label?: string}> $links */
	private function links(array $links, Page $current): string
	{
		$html = '<ul class="nav">';
		foreach ($links as $link) {
			$active = Site::normalize($link['href']) === Site::normalize($current->path);
			$html .= '<li class="nav-item"><a class="nav-link" href="' . H::url($this->site->href($link['href'])) . '"'
				. ($active ? ' aria-current="page"' : '') . '>'
				. H::e($link['label'] ?? $this->site->titleOf($link['href']) ?? $link['href']) . '</a></li>';
		}

		return $html . '</ul>';
	}
}
