<?php

declare(strict_types=1);

namespace Anthropic\Schema\Attributes;

use Attribute;

/**
 * What an `array` property holds: a class, a backed enum, or `string`, `int`, `float` or `bool`.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class ListOf
{
    public function __construct(public readonly string $type) {}
}
