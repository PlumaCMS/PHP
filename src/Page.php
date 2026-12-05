<?php

declare(strict_types=1);

namespace LWCMS\Engine;

final class Page
{
	/** @param array<string, mixed> $entry */
	public function __construct(
		public readonly string $path,
		private readonly array $entry,
		public readonly string $directory,
		private readonly string $defaultType,
		public readonly ?string $collection = null,
	) {
	}

	public function get(string $key, mixed $default = null): mixed
	{
		return $this->entry[$key] ?? $default;
	}

	public function type(): string
	{
		return $this->get('type', $this->defaultType);
	}

	public function isPublic(string $today): bool
	{
		return ! $this->get('draft', false) && $this->get('published', '') <= $today;
	}
}
