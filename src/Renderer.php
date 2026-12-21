<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use PlumaCMS\Engine\Html as H;

/** Renders the standard layout, using the classes in CLASS-SPEC. */
final class Renderer
{
	/** Names of social platforms that capitalizing alone gets wrong. */
	private const PLATFORMS = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok'];

	/** The hooks of a page and the class of each (LAY-22). */
	private const HOOKS = ['beforeNavBar' => 'before-nav-bar', 'afterNavBar' => 'after-nav-bar', 'startMainContent' => 'start-main-content', 'endMainContent' => 'end-main-content', 'startFooter' => 'start-footer', 'endFooter' => 'end-footer'];

	/** Whether the page last rendered held a form, and needs Turnstile's script. */
	public bool $hasForm = false;
	public bool $turnstile = false;
	private bool $filter = false;
	private string $path = '/';

	public function __construct(private readonly Site $site, private readonly string $today, private readonly ?Forms $forms = null)
	{
	}

	public function page(Page $page, int $number = 1): ?string
	{
		$this->path = $page->path;
		if ($page->collection !== null) {
			return $this->listing($page, $number);
		}
		return $this->document($page, $page->parent === null ? $this->plainPage($page) : $this->article($page));
	}

	/** A page: a hero or banner, then the body as sections. */
	private function plainPage(Page $page): string
	{
		$dated = $page->type() === 'BlogPosting' || $page->type() === 'Article';
		$banner = $page->get('banner', []);
		$header = $page->get('hero') !== null
			? $this->hero($page->get('hero'), $page)
			: $this->banner(
				$banner['title'] ?? $page->get('title', ''),
				isset($banner['label']) ? '<p class="meta">' . H::e($banner['label']) . '</p>' : '',
				($subtitle = $banner['subtitle'] ?? $page->get('subtitle')) ? '<p class="subtitle">' . H::e($subtitle) . '</p>' : '',
				$dated ? $this->byline($page) : '',
			);
		$body = $this->body($page);
		if (! self::sectioned($body)) {
			$body = '<section class="section"><div class="container">' . $body . '</div></section>';
		}
		if (($formats = $this->formats($page)) !== '') {
			$body .= '<div class="container">' . $formats . '</div>';
		}
		$widgets = $this->widgets($page->get('sidebar'));

		return $header . ($widgets === '' ? $body
			: '<div class="container with-sidebar trailing"><div>' . $body . '</div><aside class="sidebar widgets">' . $widgets . '</aside></div>');
	}

	private function article(Page $page): string
	{
		$docs = $this->site->isDocs($page->parent);
		$collection = $this->site->collections()[$page->parent];
		// A hero, the article's own or its collection's, takes the place of the article header.
		$template = $page->get('hero') ?? $collection['articleHero'] ?? null;
		$hero = $template === null ? '' : $this->hero($template, $page);
		$content = ($template !== null ? '' : '<header class="article-header"><h1>' . H::e($page->get('title', '')) . '</h1>'
			. ($page->get('subtitle') ? '<p class="subtitle">' . H::e($page->get('subtitle')) . '</p>' : '')
			. $this->byline($page)
			. '</header>') . $this->articleHook('beforeArticle', 'before-article', $page)
			. '<div class="article-body">' . $this->body($page) . '</div>' . $this->terms($page) . $this->formats($page)
			. $this->articleHook('afterArticle', 'after-article', $page)
			. ($docs ? $this->pager($page) : '<p class="back"><a href="' . H::url($this->site->href($collection['path'])) . '">'
				. H::e($this->label('back', ['{collection}' => $collection['title']])) . '</a></p>');
		$after = $this->below($page->parent, 'single');
		if (! $docs && $this->placed($page->parent, 'single', 'side') === '') {
			return $hero . '<article class="article"><div class="container">' . $content . '</div></article>' . $after;
		}

		return $hero . $this->beside($page->parent, $page, '<article class="article">' . $content . '</article>', 'single') . $after;
	}

	/** The site's own fragments at a hook: the page's, or else the site's (LAY-22). */
	private function hook(string $key, Page $page): string
	{
		$html = '';
		foreach ((array) ($page->get($key) ?? $this->site->get($key, [])) as $source) {
			$html .= $this->rewrite($this->site->fragment($source));
		}

		return $html === '' ? '' : '<div class="' . self::HOOKS[$key] . "\">{$html}</div>";
	}

	/** The site's own fragments at the start or end of an article (LAY-19). */
	private function articleHook(string $key, string $class, Page $page): string
	{
		$html = '';
		foreach ($this->site->hooks($page, $key) as $source) {
			// The author goes in after rewriting, so its links are not rewritten twice.
			$html .= str_replace('<pluma-author></pluma-author>', implode(' · ', $this->author($page)), $this->rewrite($this->site->fragment($source)));
		}

		return $html === '' ? '' : "<div class=\"{$class}\">{$html}</div>";
	}

	/** Links to the same content in other formats (AIX-8). */
	private function formats(Page $page): string
	{
		if ($this->site->get('formatLinks', true) === false) {
			return '';
		}
		$links = [];
		foreach ($this->site->formats($page) as $format) {
			$links[] = '<a href="' . H::url($this->site->href(Site::formatUrl($page->path, $format))) . '">'
				. H::e($this->label($format === 'md' ? 'viewMarkdown' : 'viewJson')) . '</a>';
		}

		return $links === [] ? '' : '<p class="formats">' . implode(' · ', $links) . '</p>';
	}

	/** A hero fragment, with the values of the page that shows it (HERO-4). */
	private function hero(string $source, Page $page): string
	{
		$banner = $page->get('banner', []);
		$values = [
			'title' => H::e($banner['title'] ?? $page->get('title', '')),
			'subtitle' => H::e($banner['subtitle'] ?? $page->get('subtitle') ?? ''),
			'summary' => H::e($page->get('summary') ?? $page->get('description') ?? ''),
			'byline' => $this->byline($page),
		];
		$html = preg_replace_callback(
			'~<pluma-(title|subtitle|summary|byline)></pluma-\1>~',
			static fn(array $m) => $values[$m[1]],
			$this->rewrite($this->site->fragment($source)),
		);

		return '<header class="page-hero">' . $html . '</header>';
	}

	/** Puts a collection's content next to its docs navigation, its widgets, or both. */
	private function beside(string $collection, Page $page, string $content, string $where = 'index', bool $plain = false): string
	{
		$widgets = $this->placed($collection, $where, 'side');
		if ($plain || ! $this->site->isDocs($collection)) {
			return $widgets === '' ? '<div class="container">' . $content . '</div>'
				: '<div class="container with-sidebar trailing">' . $content . '<aside class="sidebar widgets">' . $widgets . '</aside></div>';
		}
		$column = $this->sidebar($collection, $page);
		if ($widgets !== '') {
			$column = '<div class="side">' . $column . '<aside class="widgets">' . $widgets . '</aside></div>';
		}

		return '<div class="container with-sidebar">' . $column . $content . '</div>';
	}

	/** The widgets a collection shows at a position, on its index or on single articles (WID-7). */
	private function placed(string $collection, string $where, string $position): string
	{
		$html = '';
		foreach ($this->site->collections()[$collection]['areas'] ?? [] as $placement) {
			if (($placement['position'] ?? 'side') === $position && in_array($where, $placement['location'] ?? ['index', 'single'], true)) {
				$html .= $this->widgets($placement['area']);
			}
		}

		return $html;
	}

	/** The areas a collection shows below its content, or nothing. */
	private function below(string $collection, string $where): string
	{
		$widgets = $this->placed($collection, $where, 'below');

		return $widgets === '' ? '' : '<aside class="after"><div class="container"><div class="widgets">' . $widgets . '</div></div></aside>';
	}

	/** The widgets of an area, leaving out any with nothing to show. */
	private function widgets(?string $area): string
	{
		$html = '';
		foreach ($area === null ? [] : ($this->site->get('widgets', [])[$area] ?? []) as $widget) {
			$content = match ($widget['type']) {
				'html' => $this->rewrite($this->site->fragment($widget['source'])),
				'recent' => $this->linkList(array_map(
					// A blog's recent articles are dated; docs are not in date order.
					fn(Page $a) => [$a->path, $a->get('title', ''), null, $this->site->isDocs($widget['collection']) ? null : $a->get('published'), $widget['dateFormat'] ?? $this->site->dateFormat($widget['collection'])],
					array_slice(array_values($this->site->articles($widget['collection'], $this->today)), 0, $widget['count'] ?? 5),
				)),
				'terms' => $this->linkList($this->usedTerms($widget['collection'], $widget['taxonomy'], $widget['showCounts'] ?? false)),
				default => throw new \RuntimeException("Unsupported widget: {$widget['type']}"),
			};
			if ($content !== '') {
				$html .= '<div class="widget ' . ($widget['type'] === 'terms' ? 'term-list' : $widget['type']) . '"' . ($widget['type'] === 'terms' ? ' data-taxonomy="' . H::e($widget['taxonomy']) . '"' : '') . '>' . (isset($widget['title']) ? '<h2>' . H::e($widget['title']) . '</h2>' : '') . $content . '</div>';
			}
		}

		return $html;
	}

	/** @return list<array{string, string, int|null}> URL, label and, if wanted, article count of each term with public articles. */
	private function usedTerms(string $collection, string $taxonomy, bool $counts = false): array
	{
		$found = [];
		foreach ($this->site->taxonomies()[$taxonomy]['terms'] ?? [] as $term => $label) {
			if ($this->site->hasTermPage($collection, $taxonomy, (string) $term, $this->today)) {
				$found[] = [
					$this->site->termUrl($collection, $taxonomy, (string) $term),
					$label,
					$counts ? count($this->site->tagged($collection, $taxonomy, (string) $term, $this->today)) : null,
				];
			}
		}

		return $found;
	}

	/** @param array<array{0: string, 1: string, 2?: int|null, 3?: string|null}> $links */
	private function linkList(array $links): string
	{
		$html = '';
		foreach ($links as $link) {
			[$url, $label, $count] = [$link[0], $link[1], $link[2] ?? null];
			$html .= '<li><a href="' . H::url($this->site->href($url)) . '">' . H::e($label) . '</a>'
				. ($count === null ? '' : '<span class="count">' . $count . '</span>')
				. (isset($link[3]) ? '<span class="meta">' . $this->time($link[3], $link[4] ?? Dates::DEFAULT) . '</span>' : '') . '</li>';
		}

		return $html === '' ? '' : "<ul>{$html}</ul>";
	}

	private function banner(string $title, string $above = '', string ...$below): string
	{
		return '<header class="banner"><div class="container">' . $above . '<h1>' . H::e($title) . '</h1>' . implode('', $below) . '</div></header>';
	}

	/** Whether everything in a body, apart from comments and space, is inside top-level sections. */
	public static function sectioned(string $body): bool
	{
		// Attribute values are matched whole, so markup quoted inside them is not read as tags.
		preg_match_all('~<!--.*?-->|</?[a-zA-Z](?:"[^"]*"|\'[^\']*\'|[^\'">])*>|[^<]+|<~s', $body, $tokens);
		$depth = 0;
		$found = false;
		foreach ($tokens[0] as $token) {
			if (str_starts_with($token, '<!--')) {
				continue;
			}
			if (preg_match('~^<(/?)section(?=[\s/>])~i', $token, $tag) === 1) {
				$depth = max(0, $depth + ($tag[1] === '' ? 1 : -1));
				$found = true;
			} elseif ($depth === 0 && trim($token) !== '') {
				return false;
			}
		}

		return $found;
	}

	public function notFound(): string
	{
		$own = $this->site->get('notFound');
		$page = new Page('/404', ['index' => false] + ($own ?? ['title' => 'Page not found']), '.', 'WebPage');
		$this->path = $page->path;
		if ($own !== null) {
			return $this->document($page, $this->plainPage($page), canonical: false);
		}
		$main = $this->banner('Page not found')
			. '<section class="section"><div class="container"><p>The page you asked for does not exist or has moved.</p>'
			. '<p><a href="' . H::url($this->site->href('/')) . '">Go to the home page</a></p></div></section>';

		return $this->document($page, $main, canonical: false);
	}

	private function listing(Page $page, int $number): ?string
	{
		$articles = array_values($page->term === null
			? $this->site->articles($page->collection, $this->today)
			: $this->site->tagged($page->collection, $page->term[0], $page->term[1], $this->today));
		$docs = $this->site->isDocs($page->collection);
		$size = $docs ? max(1, count($articles)) : $this->site->pageSize($page->collection);
		$pages = $this->site->pageCount($page, $this->today);
		if ($number < 1 || $number > $pages) {
			return null;
		}
		$banner = $page->term === null ? $this->site->collections()[$page->collection]['banner'] ?? [] : [];
		$header = $this->banner(
			$banner['title'] ?? $page->get('title', ''),
			isset($banner['label']) ? '<p class="meta">' . H::e($banner['label']) . '</p>' : '',
			isset($banner['subtitle']) ? '<p class="subtitle">' . H::e($banner['subtitle']) . '</p>' : '',
			$page->term === null ? '' : '<p class="meta">' . H::e($this->site->taxonomies()[$page->term[0]]['title']) . ' · <a href="'
				. H::url($this->site->href($this->site->collections()[$page->collection]['path'])) . '">'
				. H::e($this->site->collections()[$page->collection]['title']) . '</a></p>',
			$page->get('description') ? '<p class="lead">' . H::e($page->get('description')) . '</p>' : '',
		);
		if ($page->term === null && $this->topics($page->collection)) {
			$main = '<section class="section">' . $this->topicBlocks($page->collection) . $this->formats($page) . '</section>';

			return $this->document($page, $header . $this->beside($page->collection, $page, $main, plain: true) . $this->below($page->collection, 'index'), number: $number, neighbors: $pages);
		}
		$main = '<section class="section"><div class="collection">';
		foreach (array_slice($articles, ($number - 1) * $size, $size) as $article) {
			$main .= '<article class="collection-item"><h2><a href="' . H::url($this->site->href($article->path)) . '">'
				. H::e($article->get('title', '')) . '</a></h2>'
				. ($article->get('subtitle') ? '<p class="subtitle">' . H::e($article->get('subtitle')) . '</p>' : '')
				. ($docs ? '' : $this->byline($article, false))
				. ($article->get('summary') ? '<p>' . H::e($article->get('summary')) . '</p>' : '')
				. ($docs ? '' : '<p class="more"><a href="' . H::url($this->site->href($article->path)) . '" aria-label="'
					. H::e($this->label('readMore') . ': ' . $article->get('title', '')) . '">' . H::e($this->label('readMore')) . '</a></p>') . '</article>';
		}
		$main .= $articles === [] ? '<p class="meta">No articles yet.</p>' : '';
		$main .= '</div>';
		$main .= $this->pagination($page, $number, $pages) . $this->formats($page);
		$main .= '</section>';

		return $this->document($page, $header . $this->beside($page->collection, $page, $main) . $this->below($page->collection, 'index'), number: $number, neighbors: $pages);
	}

	private function topics(string $collection): bool
	{
		$settings = $this->site->collections()[$collection];

		return $this->site->isDocs($collection) && ($settings['listing'] ?? '') === 'topics' && isset($settings['groupBy']);
	}

	/** One block for each topic, in the order of the navigation (COL-10, COL-11). */
	private function topicBlocks(string $collection): string
	{
		$settings = $this->site->collections()[$collection];
		$html = '';
		foreach ($this->site->grouped($collection, $this->site->articles($collection, $this->today)) as $term => $articles) {
			$term = (string) $term;
			$label = $term === '' ? '' : ($this->site->label($settings['groupBy'], $term) ?? $term);
			$url = $term === '' ? '' : $this->site->href($this->site->termUrl($collection, $settings['groupBy'], $term));
			$shown = $term === '' ? $articles : array_slice($articles, 0, $settings['perTopic'] ?? 5);
			$html .= '<section class="topic">' . ($term === '' ? '' : '<h2><a href="' . H::url($url) . '">' . H::e($label) . '</a></h2>')
				. ($term !== '' && ($about = $this->site->termDescription($settings['groupBy'], $term)) !== null ? '<p>' . H::e($about) . '</p>' : '')
				. $this->linkList(array_map(static fn(Page $a) => [$a->path, $a->get('title', '')], array_values($shown)));
			if (count($articles) > count($shown)) {
				$more = $this->label('viewAll', ['{count}' => (string) count($articles)]);
				$html .= '<p class="more"><a href="' . H::url($url) . '" aria-label="' . H::e("{$more}: {$label}") . '">' . H::e($more) . '</a></p>';
			}
			$html .= '</section>';
		}

		return $html === '' ? '<p class="meta">No articles yet.</p>' : '<div class="topics">' . $html . '</div>';
	}

	/** Every public article of a docs collection, grouped if the collection asks for it. */
	private function sidebar(string $collection, Page $current): string
	{
		$settings = $this->site->collections()[$collection];
		$this->filter = true;
		$words = H::e($this->label('filter'));
		$html = '<nav class="sidebar" aria-label="' . H::e($settings['title']) . '">'
			. '<input type="search" class="filter" placeholder="' . $words . '" aria-label="' . $words . '" autocomplete="off" hidden>'
			. '<a class="collection-home" href="' . H::url($this->site->href($settings['path'])) . '"'
			. ($settings['path'] === $current->path ? ' aria-current="page"' : '') . '>' . H::e($settings['title']) . '</a>';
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

		return $html . '<p class="filter-none" role="status" hidden>' . H::e($this->label('noMatches')) . '</p></nav>';
	}

	private function pager(Page $page): string
	{
		$articles = array_values($this->site->articles($page->parent, $this->today));
		$at = array_search($page->path, array_column($articles, 'path'), true);
		$html = '';
		foreach (['prev' => ['previous', -1], 'next' => ['next', 1]] as $rel => [$key, $step]) {
			$word = $this->label($key);
			if ($at !== false && ($other = $articles[$at + $step] ?? null) !== null) {
				$html .= '<a rel="' . $rel . '" href="' . H::url($this->site->href($other->path)) . '">' . $word . ': ' . H::e($other->get('title', '')) . '</a>';
			}
		}

		return $html === '' ? '' : '<nav class="pager" aria-label="Previous and next">' . $html . '</nav>';
	}

	private function time(string $date, string $format): string
	{
		return '<time datetime="' . H::e($date) . '">' . H::e(Dates::format($date, $format)) . '</time>';
	}

	/** Links to the term pages of an article. */
	private function terms(Page $page): string
	{
		$html = '';
		foreach ($this->site->termsOf($page) as $taxonomy => $terms) {
			$links = [];
			foreach ($terms as $term => $label) {
				$url = $this->site->termUrl($page->parent, $taxonomy, $term);
				$links[] = '<a href="' . H::url($this->site->href($url)) . '">' . H::e($label) . '</a>';
			}
			$html .= '<p data-taxonomy="' . H::e($taxonomy) . '">' . H::e($this->site->taxonomies()[$taxonomy]['title']) . ': ' . implode(', ', $links) . '</p>';
		}

		return $html === '' ? '' : '<footer class="terms">' . $html . '</footer>';
	}

	private function numbered(string $path, int $number): string
	{
		return Site::pageUrl($path, $number);
	}

	/** PAG-6 and PAG-7. */
	private function pagination(Page $page, int $number, int $count): string
	{
		if ($count < 2) {
			return '';
		}
		$link = fn(int $n, string $text, string $attributes = ''): string => '<li><a' . $attributes . ' href="'
			. H::url($this->site->href($this->numbered($page->path, $n))) . '">' . $text . '</a></li>';
		$html = $number > 1 ? $link($number - 1, H::e($this->label('previous')), ' rel="prev"') : '';
		$last = 0;
		for ($n = 1; $n <= $count; $n++) {
			if ($n !== 1 && $n !== $count && abs($n - $number) > 1) {
				continue;
			}
			if ($n - $last === 2) {
				$html .= $link($last + 1, (string) ($last + 1));
			} elseif ($n - $last > 2) {
				$html .= '<li><span class="gap" aria-hidden="true">&hellip;</span></li>';
			}
			$html .= $link($n, (string) $n, $n === $number ? ' aria-current="page"' : '');
			$last = $n;
		}
		$html .= $number < $count ? $link($number + 1, H::e($this->label('next')), ' rel="next"') : '';

		return '<nav class="pagination" aria-label="Pagination"><ul>' . $html . '</ul></nav>';
	}

	/** @param array<string, string> $values */
	private function label(string $key, array $values = []): string
	{
		$defaults = ['readMore' => 'Read more', 'viewAll' => 'View all {count} articles', 'back' => 'Back to {collection}', 'previous' => 'Previous', 'next' => 'Next', 'updated' => 'Updated {date}', 'filter' => 'Filter articles', 'noMatches' => 'No matching articles', 'menu' => 'Menu', 'colorScheme' => 'Switch color scheme', 'viewMarkdown' => 'View as Markdown', 'viewJson' => 'View as JSON'];

		return strtr($this->site->get('labels', [])[$key] ?? $defaults[$key], $values);
	}

	/**
	 * Gives links to other sites a new tab (LAY-18). A link with a target of its own keeps it.
	 */
	private function external(string $html): string
	{
		$bare = static fn(string $url): string => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
		$own = $bare($this->site->url);

		return preg_replace_callback('~<a\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i', static function (array $found) use ($bare, $own): string {
			// Attributes are read one at a time, so text inside one is never taken for another.
			preg_match_all('~\s([^\s=/>"\']+)(?:\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>"\']+)))?~', $found[0], $pairs, PREG_SET_ORDER);
			$attributes = [];
			foreach ($pairs as $pair) {
				$attributes[strtolower($pair[1])] ??= $pair[2] ?? '';
			}
			$href = trim(html_entity_decode($attributes['href'] ?? '', ENT_QUOTES | ENT_HTML5));
			if (! preg_match('~^(https?:)?//~i', $href) || isset($attributes['target']) || in_array($bare($href), ['', $own], true)) {
				return $found[0];
			}
			$tag = substr($found[0], 0, -1);
			if (! isset($attributes['rel'])) {
				$tag .= ' rel="noopener"';
			} elseif (! preg_match('~\bnoopener\b~i', $attributes['rel'])) {
				$tag = preg_replace('~(\srel\s*=\s*["\'])~i', '$1noopener ', $tag, 1);
			}

			return $tag . ' target="_blank">';
		}, $html);
	}

	private function byline(Page $page, bool $profiles = true): string
	{
		$parts = [];
		$format = $this->site->dateFormat($page->parent ?? $page->collection);
		if ($date = $page->get('published')) {
			$parts[] = $this->time($date, $format);
		}
		array_push($parts, ...$this->author($page, $profiles));
		if (($changed = $page->get('modified')) && $changed !== $page->get('published')) {
			$parts[] = '<span class="updated">' . str_replace('{date}', $this->time($changed, $format), H::e($this->label('updated'))) . '</span>';
		}

		return $parts === [] ? '' : '<p class="meta">' . implode(' · ', $parts) . '</p>';
	}

	/** @return list<string> The author's name, linked if they have a URL, and their profiles. */
	private function author(Page $page, bool $profiles = true): array
	{
		$author = $page->get('author') ?? $this->site->get('author');
		if (! ($name = $author['name'] ?? null)) {
			return [];
		}
		$link = fn(string $url, string $text): string => '<a href="' . H::url($this->site->href($url)) . '">' . H::e($text) . '</a>';
		$parts = ['<span class="author">' . (isset($author['url']) ? $link($author['url'], $name) : H::e($name)) . '</span>'];
		if ($profiles && ($social = $author['social'] ?? []) !== []) {
			$parts[] = '<span class="profiles">' . implode(' ', array_map(
				static fn(array $profile): string => $link($profile['url'], self::PLATFORMS[strtolower($profile['platform'])] ?? ucfirst($profile['platform'])),
				$social,
			)) . '</span>';
		}

		return $parts;
	}

	/** Bodies are trusted author HTML (OUT-2). Only site-relative URLs are rewritten. */
	private function body(Page $page): string
	{
		return $this->rewrite($this->site->body($page));
	}

	private function rewrite(string $body): string
	{
		$body = str_replace('<pluma-year></pluma-year>', substr($this->today, 0, 4), $body);
		$base = $this->site->basePath();
		if ($base !== '') {
			$body = preg_replace_callback(
				'#(\s(?:href|src|poster)\s*=\s*["\'])/(?!/)#i',
				static fn(array $m) => $m[1] . H::e($base) . '/',
				$body,
			);
		}

		return preg_replace_callback(Forms::ELEMENT, function (array $found): string {
			$this->hasForm = true;
			$this->turnstile = $this->turnstile || isset($this->site->get('components', [])['form'][$found[1]]['turnstileSiteKey']);

			return $this->forms?->render($found[1], $this->path) ?? '';
		}, $body);
	}

	private function document(Page $page, string $main, bool $canonical = true, int $number = 1, int $neighbors = 1): string
	{
		$site = $this->site;
		$name = $site->get('name', '');
		$section = $page->term === null ? '' : ' — ' . $site->collections()[$page->collection]['title'];
		$paged = $number > 1 ? ' — Page ' . $number : '';
		$title = $page->path === '/' ? $name : $page->get('title', '') . $section . $paged . ' — ' . $name;
		$description = $page->get('description') ?? $page->get('summary') ?? $site->get('description', '');
		$url = $page->get('canonical') ?? $site->absolute($this->numbered($page->path, $number));
		$image = $page->get('image') ?? $site->get('image');
		$article = in_array($page->type(), ['Article', 'BlogPosting'], true);

		$title1 = $page->get('title', '');
		$author = $page->get('author') ?? $site->get('author');
		$indexed = $page->get('index', true);

		$head = '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . H::e($title) . '</title>' . $this->meta('name', 'description', $description)
			. $this->meta('name', 'robots', $indexed ? 'max-image-preview:large' : 'noindex')
			. (isset($author['name']) ? $this->meta('name', 'author', $author['name']) : '')
			. ($canonical ? '<link rel="canonical" href="' . H::url($url) . '">' . $this->meta('property', 'og:url', $url) : '')
			. $this->meta('property', 'og:title', $title1)
			. $this->meta('property', 'og:description', $description)
			. $this->meta('property', 'og:site_name', $name)
			. $this->locale($page->get('language') ?? $site->get('language', 'en'))
			. $this->meta('property', 'og:type', $article ? 'article' : 'website')
			. $this->meta('name', 'twitter:card', $image ? 'summary_large_image' : 'summary')
			. $this->meta('name', 'twitter:title', $title1)
			. $this->meta('name', 'twitter:description', $description);
		if ($image) {
			$head .= $this->shareImage($image);
		}
		if ($article) {
			foreach (['article:published_time' => $page->get('published'), 'article:modified_time' => $page->get('modified')] as $key => $date) {
				$head .= $date ? $this->meta('property', $key, $date) : '';
			}
			foreach ($this->site->termsOf($page) as $terms) {
				foreach ($terms as $term) {
					$head .= $this->meta('property', 'article:tag', $term);
				}
			}
		}
		foreach (['prev' => $number - 1, 'next' => $number + 1] as $rel => $other) {
			if ($other >= 1 && $other <= $neighbors) {
				$head .= '<link rel="' . $rel . '" href="' . H::url($site->absolute($this->numbered($page->path, $other))) . '">';
			}
		}
		foreach ($site->formats($page) as $format) {
			$head .= '<link rel="alternate" type="' . Export::TYPES[$format] . '" href="' . H::url($site->absolute(Site::formatUrl($page->path, $format))) . '">';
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
		foreach ([...$site->get('scripts', []), ...$page->get('scripts', [])] as $script) {
			$head .= '<script src="' . H::url($site->href($script)) . '" defer></script>';
		}
		if ($this->turnstile) {
			$head .= '<script src="' . Forms::TURNSTILE . '/turnstile/v0/api.js" async defer></script>';
		}
		if ($this->filter) {
			$head .= '<script src="' . H::url($site->href(Filter::PATH)) . '" defer></script>';
		}
		if (Analytics::of($site) !== []) {
			$head .= '<script src="' . H::url($site->href(Analytics::PATH)) . '" defer></script>';
		}
		foreach ($this->structured($page, $url, $description, $image, $author, $canonical) as $data) {
			$head .= '<script type="application/ld+json">'
				. json_encode(['@context' => 'https://schema.org'] + $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
				. '</script>';
		}

		$footer = '';
		foreach ($site->get('footer', []) as $group) {
			$footer .= '<nav aria-label="' . H::e($group['label']) . '"><p>' . H::e($group['label']) . '</p>' . $this->links($group['links'], $page) . '</nav>';
		}
		$widgets = $this->widgets('footer');
		if ($widgets !== '') {
			$footer = '<div class="widgets">' . $widgets . '</div>' . $footer;
		}
		$navigation = $site->get('navigation', []);
		$header = $site->get('header', []);
		$end = $site->get('footerOptions', []);
		$brand = isset($header['brand']) ? $this->rewrite($site->fragment($header['brand'])) : H::e($name);

		$scheme = $site->get('colorScheme', []);
		$initial = in_array($scheme['default'] ?? 'system', ['light', 'dark'], true) ? ' data-theme="' . $scheme['default'] . '"' : '';

		return Format::document($this->external("<!doctype html>\n<html lang=\"" . H::e($page->get('language') ?? $site->get('language', 'en')) . '"' . $initial . '>'
			. "<head>{$head}</head>\n<body class=\"" . $this->bodyClasses($page) . "\"" . $this->marks($page) . "><a class=\"skip-link\" href=\"#main\">Skip to content</a>"
			. $this->hook('beforeNavBar', $page)
			. '<header class="' . H::e(trim('site-header' . (($header['fixed'] ?? false) === true ? ' fixed' : '') . ' ' . ($header['class'] ?? ''))) . '"'
			. (isset($header['id']) ? ' id="' . H::e($header['id']) . '"' : '') . '><div class="container"><a class="site-brand" href="' . H::url($site->href('/')) . '">' . $brand . '</a>'
			. ($navigation ? '<button class="menu-button" type="button" aria-expanded="false" aria-controls="site-nav" hidden><span aria-hidden="true">&#9776;</span> ' . H::e($this->label('menu')) . '</button><nav class="site-nav" id="site-nav" aria-label="Main">' . $this->links($navigation, $page, $header['menuClass'] ?? '', $header['linkClass'] ?? '') . '</nav>' : '')
			. (isset($header['extra']) ? '<div class="header-extra">' . $this->rewrite($site->fragment($header['extra'])) . '</div>' : '')
			. (($scheme['toggle'] ?? false) === true ? '<button class="color-toggle" type="button" aria-label="' . H::e($this->label('colorScheme')) . '" hidden><span aria-hidden="true">&#9680;</span></button>' : '')
			. '</div></header>' . $this->hook('afterNavBar', $page)
			. "\n<main class=\"site-main\" id=\"main\">" . $this->hook('startMainContent', $page) . $main . $this->hook('endMainContent', $page) . "</main>\n"
			. '<footer class="' . H::e(trim('site-footer ' . ($end['class'] ?? ''))) . '">' . $this->hook('startFooter', $page) . '<div class="container">' . $footer . '</div>' . $this->hook('endFooter', $page) . '</footer>'
			. (isset($end['extra']) ? $this->rewrite($site->fragment($end['extra'])) : '')
			. (($end['scrollTop'] ?? false) === true ? '<a class="scroll-top" href="#top" aria-label="Back to top"><span aria-hidden="true">&#8593;</span></a>' : '')
			. '</body></html>'));
	}

	/** Lets a theme tell collections and layouts apart. */
	/** The content type of the page, for themes (CLASS-SPEC.md). */
	private function bodyClasses(Page $page): string
	{
		if ($page->path === '/404') {
			return 'site not-found';
		}
		$classes = ['site'];
		if ($page->parent !== null) {
			$classes[] = 'single-post';
		} elseif ($page->collection !== null) {
			array_push($classes, 'collection-index', ...($page->term === null ? [] : ['term-index']));
		} else {
			array_push($classes, 'page', ...($page->path === '/' ? ['home'] : []));
		}
		if (($id = $page->collection ?? $page->parent) !== null) {
			$classes[] = $this->site->isDocs($id) ? 'docs' : 'blog';
		}

		if (is_string($own = $page->get('bodyClass')) && $page->parent === null && $page->collection === null) {
			array_push($classes, ...explode(' ', $own));
		}

		return implode(' ', array_map(H::e(...), $classes));
	}

	private function marks(Page $page): string
	{
		$id = $page->collection ?? $page->parent;

		return $id === null ? '' : ' data-collection="' . H::e((string) $id) . '" data-layout="' . ($this->site->isDocs($id) ? 'docs' : 'blog') . '"';
	}

	/**
	 * JSON-LD for the page: the site and organization on the home page, an article, and the trail
	 * to anything inside a collection (META-6 to META-8).
	 *
	 * @param array{src: string}|null $image
	 * @param array<string, string>|null $author
	 * @return list<array<string, mixed>>
	 */
	private function structured(Page $page, string $url, string $description, ?array $image, ?array $author, bool $canonical): array
	{
		$site = $this->site;
		if (! $canonical) {
			return [];
		}
		$found = [];
		if ($page->path === '/') {
			$organization = $site->get('organization');
			$found[] = array_filter(['@type' => 'WebSite', 'name' => $site->get('name'), 'url' => $site->url,
				'description' => $site->get('description'), 'inLanguage' => $site->get('language')]);
			if ($organization !== null) {
				$found[] = array_filter(['@type' => 'Organization', 'name' => $organization['name'] ?? $site->get('name'), 'url' => $site->url,
					'logo' => $site->absolute($organization['logo']), 'sameAs' => array_column($site->get('social', []), 'url')]);
			}
		}
		if (in_array($page->type(), ['Article', 'BlogPosting'], true)) {
			$found[] = array_filter([
				'@type' => $page->type(), 'headline' => $page->get('title'),
				'description' => $description, 'datePublished' => $page->get('published'),
				'dateModified' => $page->get('modified'), 'url' => $url,
				'keywords' => implode(', ', array_merge([], ...array_values(array_map('array_values', $this->site->termsOf($page))))),
				'image' => $image ? $site->absolute($image['src']) : null,
				'author' => $author ? array_filter(['@type' => 'Person', 'name' => $author['name'] ?? null, 'url' => $author['url'] ?? null,
					'sameAs' => array_column($author['social'] ?? [], 'url')]) : null,
			]);
		}
		$collection = $page->parent ?? ($page->term === null ? null : $page->collection);
		if ($collection !== null) {
			$settings = $site->collections()[$collection];
			$trail = [[$site->get('name'), $site->url], [$settings['title'], $site->absolute($settings['path'])], [$page->get('title', ''), $url]];
			$found[] = ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(
				static fn(array $step, int $at) => ['@type' => 'ListItem', 'position' => $at + 1, 'name' => $step[0], 'item' => $step[1]],
				$trail,
				array_keys($trail),
			)];
		}

		return $found;
	}

	/** Open Graph wants language_REGION, so a language without a region has no locale. */
	private function locale(string $language): string
	{
		return preg_match('/^([a-z]{2,3})-([A-Z]{2})$/', $language, $m) ? $this->meta('property', 'og:locale', $m[1] . '_' . $m[2]) : '';
	}

	/** @param array{src: string, alt?: string} $image */
	private function shareImage(array $image): string
	{
		$url = $this->site->absolute($image['src']);
		$alt = $image['alt'] ?? '';
		$html = $this->meta('property', 'og:image', $url) . $this->meta('name', 'twitter:image', $url);
		if ($alt !== '') {
			$html .= $this->meta('property', 'og:image:alt', $alt) . $this->meta('name', 'twitter:image:alt', $alt);
		}
		// Size and type are read from the file itself; remote images are not fetched.
		$file = str_starts_with($image['src'], '/assets/') && ! str_contains($image['src'], '..')
			? $this->site->root . '/public' . $image['src'] : '';
		$size = $file !== '' && is_file($file) ? @getimagesize($file) : false;
		if ($size !== false) {
			$html .= $this->meta('property', 'og:image:width', (string) $size[0])
				. $this->meta('property', 'og:image:height', (string) $size[1])
				. $this->meta('property', 'og:image:type', $size['mime']);
		}

		return $html;
	}

	private function meta(string $kind, string $key, string $value): string
	{
		return '<meta ' . $kind . '="' . $key . '" content="' . H::e($value) . '">';
	}

	private static function classes(string $own): string
	{
		return $own === '' ? '' : ' class="' . H::e($own) . '"';
	}

	/** @param list<array{href?: string, label?: string, children?: list<array{href: string, label?: string}>}> $links */
	private function links(array $links, Page $current, string $list = '', string $item = ''): string
	{
		$html = '<ul' . self::classes($list) . '>';
		foreach ($links as $n => $link) {
			$children = $link['children'] ?? [];
			if (!$children) {
				$html .= '<li>' . $this->anchor($link, $this->mark($link['href'], $current), $item) . '</li>';
				continue;
			}
			$id = 'submenu-' . ($n + 1);
			$sub = '';
			$within = false;
			foreach ($children as $child) {
				$mark = $this->mark($child['href'], $current);
				$within = $within || $mark !== '';
				$sub .= '<li>' . $this->anchor($child, $mark, $item) . '</li>';
			}
			// The script enables the button; without it the list is simply shown under the label.
			$html .= '<li class="has-submenu"><button class="submenu-button" type="button" aria-expanded="false" aria-controls="' . $id . '"'
				. ($within ? ' aria-current="true"' : '') . ' disabled>' . H::e($link['label']) . ' <span aria-hidden="true">&#9662;</span></button>'
				. '<ul class="submenu" id="' . $id . '">' . $sub . '</ul></li>';
		}

		return $html . '</ul>';
	}

	/** The aria-current value of a menu link: page, true for a parent, or nothing. */
	private function mark(string $href, Page $current): string
	{
		$target = Site::normalize($href);
		$path = Site::normalize($current->path);
		if ($target === $path) {
			return 'page';
		}

		// The home link is above every page, so it is never marked as a parent.
		return $target !== '/' && str_starts_with($path, $target . '/') ? 'true' : '';
	}

	/** @param array{href: string, label?: string} $link */
	private function anchor(array $link, string $mark, string $class): string
	{
		return '<a' . self::classes($class) . ' href="' . H::url($this->site->href($link['href'])) . '"'
			. ($mark !== '' ? ' aria-current="' . $mark . '"' : '') . '>' . H::e($this->linkText($link)) . '</a>';
	}

	/** @param array{href: string, label?: string} $link */
	private function linkText(array $link): string
	{
		return $link['label'] ?? $this->site->titleOf($link['href']) ?? $link['href'];
	}
}
