<?php

declare(strict_types=1);

namespace Anthropic\Schema\Attributes;

use Attribute;

/**
 * The description a class or one of its constructor's properties has in its schema, or a tool (its class, its
 * `__invoke()` or its closure) and one of its parameters in its definition.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
class Description
{
    public function __construct(public readonly string $description) {}
}
