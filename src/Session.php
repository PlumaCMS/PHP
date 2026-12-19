<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/**
 * What a visitor's forms need to remember. Only pages with a form start a session, so
 * other pages set no cookie.
 */
class Session
{
	private bool $started = false;

	public function __construct(private readonly bool $secure = true)
	{
	}

	public function get(string $key): mixed
	{
		$this->start();

		return $_SESSION[$key] ?? null;
	}

	public function set(string $key, mixed $value): void
	{
		$this->start();
		if ($value === null) {
			unset($_SESSION[$key]);
		} else {
			$_SESSION[$key] = $value;
		}
	}

	/** REQ-2. */
	private function start(): void
	{
		if ($this->started) {
			return;
		}
		$this->started = true;
		if (session_status() !== PHP_SESSION_ACTIVE && ! session_start([
			'name' => 'pluma_session', 'cookie_httponly' => true, 'cookie_secure' => $this->secure,
			'cookie_samesite' => 'Lax', 'use_strict_mode' => true, 'use_only_cookies' => true,
			'cache_limiter' => '',
		])) {
			throw new \RuntimeException('Could not start a session');
		}
	}
}
