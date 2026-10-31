<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * One of the browser's tabs, as a `browser_state` block lists it.
 */
class Tab
{
    public function __construct(
        public readonly string $tabId,
        public readonly string $url,
        public readonly string $title = '',
        public readonly bool $active = false,
    ) {}
}
