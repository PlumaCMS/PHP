<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/**
 * The front controller of a site, in one call. A site's public/index.php loads the engine
 * through Composer and hands over its own directory (ENGINE-SPEC.md, DST-2):
 *
 *     require dirname(__DIR__) . '/vendor/autoload.php';
 *     PlumaCMS\Engine\Entry::run(dirname(__DIR__));
 */
final class Entry
{
	/**
	 * @param array<string, mixed> $server
	 * @param array<string, mixed> $post
	 */
	public static function respond(string $siteDir, array $server, array $post = []): array
	{
		return Engine::handle(
			$siteDir,
			(string) ($server['REQUEST_METHOD'] ?? 'GET'),
			(string) ($server['REQUEST_URI'] ?? '/'),
			request: ['server' => $server, 'post' => $post],
		);
	}

	public static function run(string $siteDir): void
	{
		ini_set('display_errors', '0');
		$response = self::respond($siteDir, $_SERVER, $_POST);
		http_response_code($response['status']);
		foreach ($response['headers'] as $name => $value) {
			header("{$name}: {$value}");
		}
		echo $response['body'];
	}
}
