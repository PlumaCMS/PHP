<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/** Redirects from ROUTING-SPEC and TAXONOMY-SPEC. Targets come from the site, never from the request. */
final class Router
{
	public function __construct(private readonly Site $site, private readonly string $today)
	{
	}

	/**
	 * Where a request should be sent, or null to handle it where it is. A dead old link,
	 * naming an unknown or private article or term, is reported as false: it is a 404.
	 *
	 * @param array<mixed> $query
	 */
	public function redirect(string $path, array $query): string|false|null
	{
		$legacy = str_ends_with($path, '/index.php');
		if ($legacy) {
			$path = substr($path, 0, -strlen('index.php'));
		}
		$wanted = Site::normalize($path);

		foreach ($this->site->collections() as $id => $collection) {
			if (Site::normalize($collection['path']) === $wanted) {
				$old = $this->oldQuery($id, $collection, $query);
				if ($old !== null) {
					return $old;
				}
			}
		}
		foreach ($this->site->get('redirects', []) as $from => $to) {
			if (Site::normalize($from) === $wanted) {
				return $this->site->href($to);
			}
		}
		foreach ($this->site->collections() as $id => $collection) {
			$prefix = rtrim(Site::normalize($collection['path']), '/') . '/';
			$rest = str_starts_with($wanted, $prefix) ? explode('/', substr($wanted, strlen($prefix))) : [];
			if (count($rest) === 2 && in_array($rest[0], $this->site->taxonomiesOf($id), true)) {
				$term = $this->site->matchTerm($rest[0], $rest[1]);
				if ($term !== null && ($term !== $rest[1] || $legacy) && $this->site->hasTermPage($id, $rest[0], $term, $this->today)) {
					return $this->site->href($this->site->termUrl($id, $rest[0], $term));
				}
			}
		}
		$moved = $this->pageNumber($wanted, $query);
		if ($moved !== null) {
			return $moved;
		}
		if ($legacy && ($page = $this->site->find($path, $this->today)) !== null) {
			return $this->site->href($page->path);
		}

		return null;
	}

	/**
	 * PAG-3: page numbers have one form.
	 *
	 * @param array<mixed> $query
	 */
	private function pageNumber(string $wanted, array $query): string|false|null
	{
		$numbered = preg_match('~^(.*)/page/([0-9]+)$~', $wanted, $match) === 1;
		if (! $numbered && ! isset($query['page'])) {
			return null;
		}
		$listing = $this->site->find($numbered ? ($match[1] === '' ? '/' : $match[1]) : $wanted, $this->today);
		if ($listing === null || $listing->collection === null) {
			return null;
		}
		$count = $this->site->pageCount($listing, $this->today);
		if ($numbered) {
			$number = (int) $match[2];
			$canonical = $number === 1 || $match[2] !== (string) $number;

			return $canonical && $number >= 1 && $number <= $count ? $this->site->href(Site::pageUrl($listing->path, $number)) : null;
		}
		$value = $query['page'];
		$number = is_string($value) && ctype_digit($value) ? (int) $value : 0;

		return $number >= 1 && $number <= $count ? $this->site->href(Site::pageUrl($listing->path, $number)) : false;
	}

	/**
	 * @param array<string, mixed> $collection
	 * @param array<mixed> $query
	 */
	private function oldQuery(string $id, array $collection, array $query): string|false|null
	{
		$parameter = $collection['redirectQuery'] ?? null;
		if ($parameter !== null && isset($query[$parameter])) {
			$slug = $query[$parameter];
			$url = is_string($slug) ? rtrim($collection['path'], '/') . '/' . $slug : null;

			return $url !== null && isset($this->site->articles($id, $this->today)[$url]) ? $this->site->href($url) : false;
		}
		foreach ($this->site->taxonomiesOf($id) as $taxonomy) {
			if (isset($query[$taxonomy])) {
				$value = $query[$taxonomy];
				$term = is_string($value) ? $this->site->matchTerm($taxonomy, $value) : null;

				return $term !== null && $this->site->hasTermPage($id, $taxonomy, $term, $this->today)
					? $this->site->href($this->site->termUrl($id, $taxonomy, $term))
					: false;
			}
		}

		return null;
	}
}
