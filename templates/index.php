<?php

/** Production front controller, copied into a build by bin/build. */

declare(strict_types=1);

ini_set('display_errors', '0');

require_once dirname(__DIR__) . '/engine/autoload.php';

$response = PlumaCMS\Engine\Engine::handle(
	dirname(__DIR__) . '/site',
	$_SERVER['REQUEST_METHOD'] ?? 'GET',
	$_SERVER['REQUEST_URI'] ?? '/',
	envFile: dirname(__DIR__) . '/.env', // kept across rebuilds
	request: ['server' => $_SERVER, 'post' => $_POST],
);
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
	header("{$name}: {$value}");
}
echo $response['body'];
