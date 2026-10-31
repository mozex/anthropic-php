<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * A `screenshot` or `zoom` answer: the image, base64 without a `data:` prefix, sent as it is (the API never resizes a
 * toolset's image, and refuses one too large).
 */
class Screenshot
{
    public function __construct(
        public readonly string $data,
        public readonly string $mediaType = 'image/png',
    ) {}
}
