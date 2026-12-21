<?php

declare(strict_types=1);

namespace PlumaCMS\Engine;

use DateTimeImmutable;

/** Writes a date as a person reads it, from the tokens of COLLECTION-SPEC (COL-17). */
final class Dates
{
	public const DEFAULT = 'MMMM D, YYYY';

	private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

	/** A date written YYYY-MM-DD, in a format of tokens; anything else in the date is returned as it is. */
	public static function format(string $date, string $format = self::DEFAULT): string
	{
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
			return $date;
		}
		[$year, $month, $day] = [(int) $parsed->format('Y'), (int) $parsed->format('n'), (int) $parsed->format('j')];

		return (string) preg_replace_callback('/\[([^\]]*)\]|YYYY|YY|MMMM|MMM|MM|M|DD|D/', static fn(array $m): string => match ($m[0]) {
			'YYYY' => sprintf('%04d', $year),
			'YY' => sprintf('%02d', $year % 100),
			'MMMM' => self::MONTHS[$month - 1],
			'MMM' => substr(self::MONTHS[$month - 1], 0, 3),
			'MM' => sprintf('%02d', $month),
			'M' => (string) $month,
			'DD' => sprintf('%02d', $day),
			'D' => (string) $day,
			default => $m[1],
		}, $format);
	}
}
