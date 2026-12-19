<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/** The live sitemap.xml and robots.txt. The rules are in SEO-SPEC and ROUTING-SPEC. */
final class Discovery
{
	public function __construct(private readonly Site $site, private readonly string $today)
	{
	}

	public function robots(): string
	{
		return "User-agent: *\nAllow: /\n\nSitemap: {$this->site->url}sitemap.xml\n";
	}

	public function sitemap(): string
	{
		$urls = [];
		foreach ($this->site->get('pages', []) as $path => $entry) {
			$this->add($urls, new Page($path, $entry, '.', 'WebPage'));
		}
		foreach ($this->site->collections() as $id => $collection) {
			$latest = '';
			foreach ($this->site->articles($id, $this->today) as $article) {
				$latest = max($latest, $this->modified($article));
				$this->add($urls, $article);
			}
			$urls[$collection['path']] = $latest;
			foreach ($this->site->taxonomiesOf($id) as $taxonomy) {
				foreach (array_keys($this->site->taxonomies()[$taxonomy]['terms'] ?? []) as $term) {
					$tagged = $this->site->tagged($id, $taxonomy, (string) $term, $this->today);
					if ($tagged !== []) {
						$urls[$this->site->termUrl($id, $taxonomy, (string) $term)] = max(array_map($this->modified(...), $tagged));
					}
				}
			}
		}
		ksort($urls, SORT_STRING);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ($urls as $path => $date) {
			$encoded = preg_replace_callback('#[^A-Za-z0-9\-_.~$&+,/:;=@]#', static fn(array $m) => rawurlencode($m[0]), $path);
			$xml .= "  <url>\n    <loc>" . htmlspecialchars($this->site->absolute($encoded), ENT_XML1) . "</loc>\n"
				. ($date === '' ? '' : '    <lastmod>' . htmlspecialchars($date, ENT_XML1) . "</lastmod>\n")
				. "  </url>\n";
		}

		return $xml . "</urlset>\n";
	}

	/** @param array<string, string> $urls */
	private function add(array &$urls, Page $page): void
	{
		$canonical = $page->get('canonical');
		if ($page->isPublic($this->today) && $page->get('index', true) && ($canonical === null || $canonical === $this->site->absolute($page->path))) {
			$urls[$page->path] = $this->modified($page);
		}
	}

	private function modified(Page $page): string
	{
		return $page->get('modified') ?? $page->get('published', '');
	}
}
