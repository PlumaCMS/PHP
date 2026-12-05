<?php

declare(strict_types=1);

namespace LWCMS\Engine;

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
	 * Widens the policy for the external style sheets the site lists (AST-6), and no further.
	 *
	 * @param list<string> $styles
	 */
	private static function policy(array $styles): string
	{
		$sheets = $fonts = [];
		foreach ($styles as $style) {
			// Only a plain origin may reach the header.
			if (preg_match('~^https://([A-Za-z0-9.-]+(?::[0-9]+)?)/~', $style, $found) !== 1) {
				continue;
			}
			$sheets["https://{$found[1]}"] = true;
			if (strtolower($found[1]) === 'fonts.googleapis.com') {
				$fonts['https://fonts.gstatic.com'] = true;
			}
		}
		$policy = self::HEADERS['Content-Security-Policy'];
		foreach (['style-src' => $sheets, 'font-src' => $fonts] as $directive => $origins) {
			if ($origins !== []) {
				$policy .= "; {$directive} 'self' " . implode(' ', array_keys($origins));
			}
		}

		return $policy;
	}

	/**
	 * Handles one request. The request line is passed in, so nothing else reads superglobals.
	 *
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function handle(string $siteDir, string $method, string $uri, ?string $urlOverride = null, ?string $today = null, ?string $envFile = null): array
	{
		try {
			if ($method !== 'GET' && $method !== 'HEAD') {
				return self::response(405, 'Method not allowed', ['Allow' => 'GET, HEAD']);
			}
			$env = Env::load($envFile ?? $siteDir . '/.env');
			$site = Site::load($siteDir, $urlOverride ?? $env->get('LW_SITE_URL'));
			$today ??= $site->today();
			$renderer = new Renderer($site, $today);

			[$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
			$path = rawurldecode($path);
			$base = $site->basePath();
			if ($base !== '' && str_starts_with($path, $base . '/')) {
				$path = substr($path, strlen($base));
			}
			parse_str($query, $params);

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
			$number = $params['page'] ?? '1';

			$page = $target === false ? null : $site->find($path, $today);
			$html = $page !== null && is_string($number) && ctype_digit($number) ? $renderer->page($page, (int) $number) : null;
			$response = $html === null ? self::response(404, $renderer->notFound()) : self::response(200, $html);
			$response['headers']['Content-Security-Policy'] = self::policy($site->get('styles', []));
		} catch (Throwable $error) {
			// ERR-1: details go to the log, never to the visitor.
			error_log('LWCMS: ' . $error);
			$response = self::response(500, 'Something went wrong.');
		}
		return self::finish($method, $response);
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
