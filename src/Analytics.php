<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/** Starts the analytics services a site names (CONTENT-SPEC.md, ANA-1 to ANA-4). */
final class Analytics
{
	public const PATH = '/pluma/analytics.js';

	private const PROVIDERS = [
		'google' => [
			'id' => '/^G-[A-Z0-9]{4,20}$/D',
			'script-src' => ['https://www.googletagmanager.com'],
			'connect-src' => ['https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://*.googletagmanager.com'],
		],
		'clarity' => [
			'id' => '/^[a-z0-9]{5,20}$/D',
			'script-src' => ['https://www.clarity.ms', 'https://*.clarity.ms'],
			'connect-src' => ['https://*.clarity.ms', 'https://c.bing.com'],
		],
	];

	/**
	 * The providers to load: those with a well-formed ID, unless the site's URL is local.
	 *
	 * @return array<string, string>
	 */
	public static function of(Site $site): array
	{
		$host = strtolower((string) parse_url((string) $site->get('url', ''), PHP_URL_HOST));
		if ($host === '' || preg_match('~^(localhost|127(\.[0-9]+){3}|\[::1\]|.+\.(localhost|test))$~D', $host) === 1) {
			return [];
		}
		$found = [];
		$named = $site->get('analytics', []);
		foreach (self::PROVIDERS as $name => $provider) {
			$id = is_array($named) ? $named[$name] ?? null : null;
			if (is_string($id) && preg_match($provider['id'], $id) === 1) {
				$found[$name] = $id;
			}
		}

		return $found;
	}

	/**
	 * @param array<string, string> $analytics
	 * @return array{script-src: list<string>, connect-src: list<string>}
	 */
	public static function sources(array $analytics): array
	{
		$sources = ['script-src' => [], 'connect-src' => []];
		foreach (array_keys($analytics) as $name) {
			foreach ($sources as $directive => $list) {
				$sources[$directive] = [...$list, ...self::PROVIDERS[$name][$directive]];
			}
		}

		return $sources;
	}

	/** @param array<string, string> $analytics IDs that of() has checked. */
	public static function script(array $analytics): string
	{
		$js = "(function () {\n"
			. "  function load(src) { var s = document.createElement('script'); s.async = true; s.src = src; document.head.appendChild(s); }\n";
		if (isset($analytics['google'])) {
			$id = $analytics['google'];
			$js .= "  window.dataLayer = window.dataLayer || [];\n"
				. "  window.gtag = function () { window.dataLayer.push(arguments); };\n"
				. "  window.gtag('js', new Date());\n"
				. "  window.gtag('config', '{$id}');\n"
				. "  load('https://www.googletagmanager.com/gtag/js?id={$id}');\n";
		}
		if (isset($analytics['clarity'])) {
			$js .= "  window.clarity = window.clarity || function () { (window.clarity.q = window.clarity.q || []).push(arguments); };\n"
				. "  load('https://www.clarity.ms/tag/{$analytics['clarity']}');\n";
		}

		return $js . "})();\n";
	}
}
