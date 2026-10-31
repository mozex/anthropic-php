<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * A `navigate` answer: where the page ended up, read to Claude as `Navigated to {url} — {title} (HTTP {status})`.
 */
class Navigation
{
    public function __construct(
        public readonly string $url,
        public readonly ?int $status = null,
        public readonly ?string $title = null,
    ) {}
}
