<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use Throwable;

final class Engine
{
	private const HEADERS = [
		'Content-Type' => 'text/html; charset=utf-8',
		'X-Content-Type-Options' => 'nosniff',
		'Referrer-Policy' => 'strict-origin-when-cross-origin',
		'X-Frame-Options' => 'DENY',
		'Content-Security-Policy' => "default-src 'self'; img-src 'self' https: data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
	];

	/**
	 * Widens the policy for the external style sheets, scripts and analytics the site
	 * lists (AST-6, AST-7, ANA-3), and no further.
	 *
	 * @param list<string> $styles
	 * @param list<string> $scripts
	 * @param array<string, string> $analytics
	 */
	private static function policy(array $styles, array $scripts, array $analytics): string
	{
		$sheets = self::origins($styles);
		// An icon sheet loads its font from its own origin; Google Fonts serves them from another.
		$fonts = in_array('https://fonts.googleapis.com', $sheets, true) ? [...$sheets, 'https://fonts.gstatic.com'] : $sheets;
		$policy = self::HEADERS['Content-Security-Policy'];
		$needed = Analytics::sources($analytics);
		$directives = [
			'style-src' => $sheets,
			'font-src' => $fonts,
			'script-src' => array_values(array_unique([...self::origins($scripts), ...$needed['script-src']])),
			'connect-src' => $needed['connect-src'],
		];
		foreach ($directives as $directive => $origins) {
			if ($origins !== []) {
				$policy .= "; {$directive} 'self' " . implode(' ', $origins);
			}
		}

		return $policy;
	}

	/**
	 * @param list<string> $urls
	 * @return list<string>
	 */
	private static function origins(array $urls): array
	{
		$found = [];
		foreach ($urls as $url) {
			// Only a plain origin may reach the header.
			if (preg_match('~^https://([A-Za-z0-9.-]+(?::[0-9]+)?)/~', $url, $match) === 1) {
				$found['https://' . strtolower($match[1])] = true;
			}
		}

		return array_keys($found);
	}

	/**
	 * Handles one request. The request line is passed in, so nothing else reads superglobals.
	 *
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function handle(
		string $siteDir,
		string $method,
		string $uri,
		?string $urlOverride = null,
		?string $today = null,
		?string $envFile = null,
		array $request = [],
	): array
	{
		try {
			if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'POST') {
				return self::response(405, 'Method not allowed', ['Allow' => 'GET, HEAD']);
			}
			$env = Env::load($envFile ?? $siteDir . '/.env');
			$site = Site::load($siteDir, $urlOverride ?? $env->get('PLUMA_SITE_URL'));
			$today ??= $site->today();
			$session = $request['session'] ?? new Session(str_starts_with($site->url, 'https://'));
			$forms = new Forms($site, $env, $session, $request['send'] ?? null, $request['verify'] ?? null, $request['rateDir'] ?? null);
			$renderer = new Renderer($site, $today, $forms);

			[$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
			$path = rawurldecode($path);
			$base = $site->basePath();
			if ($base !== '' && str_starts_with($path, $base . '/')) {
				$path = substr($path, strlen($base));
			}
			parse_str($query, $params);

			$analytics = Analytics::of($site);
			if ($path === Analytics::PATH && $analytics !== []) {
				return self::finish($method, self::response(200, Analytics::script($analytics), ['Content-Type' => 'text/javascript; charset=utf-8']));
			}

			if ($path === Filter::PATH) {
				return self::finish($method, self::response(200, Filter::SCRIPT, ['Content-Type' => 'text/javascript; charset=utf-8']));
			}

			$status = 200;
			if ($method === 'POST') {
				// Only a page that holds a form takes a POST.
				$posted = $site->find($path, $today);
				$onPage = $posted === null || $posted->collection !== null ? [] : self::formsOn($site, $posted);
				if ($onPage === []) {
					return self::response(405, 'Method not allowed', ['Allow' => 'GET, HEAD']);
				}
				$server = $request['server'] ?? [];
				$status = $forms->submit($onPage, $request['post'] ?? [], self::address($server, $env), (int) ($server['CONTENT_LENGTH'] ?? 0));
				if ($status === 303) {
					return self::response(303, '', ['Location' => $site->href($posted->path), 'Cache-Control' => 'no-store']);
				}
			}

			$router = new Router($site, $today);
			$target = $router->redirect($path, $params);
			if (is_string($target)) {
				return self::finish($method, self::response(301, '', ['Location' => $target]));
			}
			if ($path === '/sitemap.xml') {
				return self::finish($method, self::response(200, (new Discovery($site, $today))->sitemap(), ['Content-Type' => 'application/xml; charset=utf-8']));
			}
			if ($path === '/robots.txt') {
				return self::finish($method, self::response(200, (new Discovery($site, $today))->robots(), ['Content-Type' => 'text/plain; charset=utf-8']));
			}
			$number = 1;
			$page = $target === false || isset($params['page']) ? null : $site->find($path, $today);
			if ($page === null && $target !== false && ! isset($params['page']) && preg_match('~^(.*)/page/([0-9]+)/?$~', $path, $match) === 1) {
				// PAG-1: a numbered page of a listing.
				$listing = $site->find($match[1] === '' ? '/' : $match[1], $today);
				if ($listing !== null && $listing->collection !== null) {
					[$page, $number] = [$listing, (int) $match[2]];
				}
			}
			if ($page === null && $target !== false && ($export = self::export($site, $today, $path)) !== null) {
				return self::finish($method, $export);
			}
			$html = $page !== null && $number >= 1 ? $renderer->page($page, $number) : null;
			$response = $html === null ? self::response(404, $renderer->notFound()) : self::response($status, $html);
			if ($renderer->hasForm) {
				$response['headers']['Cache-Control'] = 'no-store';
			}
			$response['headers']['Content-Security-Policy'] = self::policy($site->get('styles', []), [...$site->get('scripts', []), ...($html === null ? [] : $page->get('scripts', []))], $analytics);
			if (! str_starts_with($site->url, 'https://')) {
				// OUT-4: a site served over http may load images over http too.
				$response['headers']['Content-Security-Policy'] = str_replace("img-src 'self' https:", "img-src 'self' https: http:", $response['headers']['Content-Security-Policy']);
			}
			if ($renderer->turnstile) {
				$response['headers']['Content-Security-Policy'] = self::withTurnstile($response['headers']['Content-Security-Policy']);
			}
		} catch (Throwable $error) {
			// ERR-1: details go to the log, never to the visitor.
			error_log('Pluma CMS: ' . $error);
			$response = self::response(500, 'Something went wrong.');
		}
		return self::finish($method, $response);
	}

	/** AIX-2: a public page's address followed by .md or .json, where that format is on. */
	private static function export(Site $site, string $today, string $path): ?array
	{
		if (preg_match('~^(.*[^/])\.(md|json)$~', $path, $match) !== 1) {
			return null;
		}
		$number = 1;
		$page = $site->find($match[1], $today) ?? ($match[1] === '/index' ? $site->find('/', $today) : null);
		if ($page === null && preg_match('~^(.*)/page/([1-9][0-9]*)$~', $match[1], $numbered) === 1) {
			// PAG-9: a numbered page of a listing.
			$page = $site->find($numbered[1] === '' ? '/' : $numbered[1], $today);
			$number = (int) $numbered[2];
			if ($page === null || $page->collection === null || $number < 2 || $number > $site->formatPageCount($page->collection, $today)) {
				return null;
			}
		}
		if ($page === null || ! in_array($match[2], $site->formats($page), true)) {
			return null;
		}

		return self::response(200, (new Export($site, $today))->render($page, $match[2], $number), [
			'Content-Type' => Export::TYPES[$match[2]] . '; charset=utf-8',
			'X-Robots-Tag' => 'noindex',
			'Link' => '<' . ($page->get('canonical') ?? $site->absolute($page->path)) . '>; rel="canonical"',
		]);
	}

	/** @return list<string> Names of the forms in a page's hero, body and article fragments. */
	public static function formsOn(Site $site, Page $page): array
	{
		$html = ($page->get('hero') === null ? '' : $site->fragment($page->get('hero'))) . $site->body($page);
		foreach ([...$site->hooks($page, 'beforeArticle'), ...$site->hooks($page, 'afterArticle')] as $source) {
			$html .= $site->fragment($source);
		}
		preg_match_all(Forms::ELEMENT, $html, $found);

		return $found[1];
	}

	/** REQ-3: a forwarded address counts only when it comes from the configured proxy. */
	private static function address(array $server, Env $env): string
	{
		$address = (string) ($server['REMOTE_ADDR'] ?? '');
		if ($address !== '' && $address === $env->get('PLUMA_TRUSTED_PROXY') && isset($server['HTTP_X_FORWARDED_FOR'])) {
			$forwarded = explode(',', (string) $server['HTTP_X_FORWARDED_FOR']);

			return trim((string) end($forwarded));
		}

		return $address;
	}

	private static function withTurnstile(string $policy): string
	{
		$policy = str_contains($policy, 'script-src')
			? str_replace("script-src 'self'", "script-src 'self' " . Forms::TURNSTILE, $policy)
			: $policy . "; script-src 'self' " . Forms::TURNSTILE;

		return $policy . "; frame-src 'self' " . Forms::TURNSTILE;
	}

	private static function finish(string $method, array $response): array
	{
		if ($method === 'HEAD') {
			$response['body'] = '';
		}

		return $response;
	}

	/** @param array<string, string> $headers */
	private static function response(int $status, string $body, array $headers = []): array
	{
		return ['status' => $status, 'headers' => $headers + self::HEADERS, 'body' => $body];
	}
}
