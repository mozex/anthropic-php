<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * A computer `cursor_position` answer, in screenshot pixels, read to Claude as `X={x}, Y={y}`.
 */
class CursorPosition
{
    public function __construct(
        public readonly int $x,
        public readonly int $y,
    ) {}
}
