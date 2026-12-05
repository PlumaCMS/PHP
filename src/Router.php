<?php

declare(strict_types=1);

namespace LWCMS\Engine;

/** Redirects from ROUTING-SPEC. Targets come from the site, never from the request. */
final class Router
{
	public function __construct(private readonly Site $site, private readonly string $today)
	{
	}

	/** @param array<mixed> $query */
	public function redirect(string $path, array $query): ?string
	{
		$legacy = str_ends_with($path, '/index.php');
		if ($legacy) {
			$path = substr($path, 0, -strlen('index.php'));
		}
		$wanted = Site::normalize($path);

		foreach ($this->site->collections() as $id => $collection) {
			$parameter = $collection['redirectQuery'] ?? null;
			if ($parameter === null || Site::normalize($collection['path']) !== $wanted || ! isset($query[$parameter])) {
				continue;
			}
			$slug = $query[$parameter];
			if (is_string($slug)) {
				$url = rtrim($collection['path'], '/') . '/' . $slug;
				if (isset($this->site->articles($id, $this->today)[$url])) {
					return $this->site->href($url);
				}
			}

			return null;
		}
		foreach ($this->site->get('redirects', []) as $from => $to) {
			if (Site::normalize($from) === $wanted) {
				return $this->site->href($to);
			}
		}
		if ($legacy && ($page = $this->site->find($path, $this->today)) !== null) {
			return $this->site->href($page->path);
		}

		return null;
	}

	/**
	 * True when the request names an old article that is unknown or private, which is a 404.
	 *
	 * @param array<mixed> $query
	 */
	public function isDeadArticle(string $path, array $query): bool
	{
		foreach ($this->site->collections() as $collection) {
			$parameter = $collection['redirectQuery'] ?? null;
			$wanted = Site::normalize(preg_replace('#/index\.php$#', '/', $path));
			if ($parameter !== null && isset($query[$parameter]) && Site::normalize($collection['path']) === $wanted) {
				return true;
			}
		}

		return false;
	}
}
