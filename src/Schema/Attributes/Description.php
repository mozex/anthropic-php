<?php

declare(strict_types=1);

namespace Anthropic\Schema\Attributes;

use Attribute;

/**
 * The description a class or one of its constructor's properties has in its schema.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Description
{
    public function __construct(public readonly string $description) {}
}
