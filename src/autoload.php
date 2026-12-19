<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
	$prefix = 'PlumaCMS\\Engine\\';
	if (str_starts_with($class, $prefix)) {
		require_once __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
	}
});

// PHPMailer, for pluma-form: copied into a build, or installed beside the engine.
if (is_dir(__DIR__ . '/lib/PHPMailer')) {
	spl_autoload_register(static function (string $class): void {
		if (str_starts_with($class, 'PHPMailer\\PHPMailer\\')) {
			require_once __DIR__ . '/lib/PHPMailer/' . substr($class, strlen('PHPMailer\\PHPMailer\\')) . '.php';
		}
	});
} elseif (is_file(__DIR__ . '/../vendor/autoload.php')) {
	require_once __DIR__ . '/../vendor/autoload.php';
}
