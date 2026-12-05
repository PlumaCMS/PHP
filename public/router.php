<?php

/** Router for PHP's built-in server. For local development only. */

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

$site = getenv('LW_SITE');
$uri = $_SERVER['REQUEST_URI'];
$path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));

// Files in the site's public directory are served as they are. PHP is never run from there.
$public = realpath($site . '/public');
$file = $public ? realpath($public . $path) : false;
if ($file !== false && str_starts_with($file, $public . '/') && is_file($file)) {
	$types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'txt' => 'text/plain', 'xml' => 'application/xml'];
	$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
	header('Content-Type: ' . ($types[$extension] ?? mime_content_type($file)));
	header('X-Content-Type-Options: nosniff');
	readfile($file);

	return true;
}

$response = LWCMS\Engine\Engine::handle($site, $_SERVER['REQUEST_METHOD'], $uri, getenv('LW_SITE_URL') ?: null);
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
	header("{$name}: {$value}");
}
echo $response['body'];

return true;
