<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

/** All output goes through these. */
final class Html
{
	public static function e(string $value): string
	{
		return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
	}

	/** An escaped URL attribute, limited to the schemes allowed by OUT-3. */
	public static function url(string $value): string
	{
		$compact = trim(str_replace(["\t", "\r", "\n"], '', $value));
		if (preg_match('#^([^/?\#]*?):#', $compact, $m) && ! in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)) {
			return '#';
		}

		return self::e($compact);
	}
}
