<?php

declare(strict_types=1);

namespace Anthropic\Schema\Attributes;

use Attribute;

/**
 * A property's constraints. The API takes `pattern`, `format` (one of the ten it supports) and `minItems` of 0 or 1;
 * the others are moved into the description it's sent, and `parse()` checks every one on the reply.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Constraints
{
    public function __construct(
        public readonly int|float|null $minimum = null,
        public readonly int|float|null $maximum = null,
        public readonly int|float|null $exclusiveMinimum = null,
        public readonly int|float|null $exclusiveMaximum = null,
        public readonly int|float|null $multipleOf = null,
        public readonly ?int $minLength = null,
        public readonly ?int $maxLength = null,
        public readonly ?string $pattern = null,
        public readonly ?string $format = null,
        public readonly ?int $minItems = null,
        public readonly ?int $maxItems = null,
    ) {}

    /**
     * The constraints set, as schema keywords.
     *
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        /** @var array<string, int|float|string> */
        return array_filter(get_object_vars($this), fn (mixed $value): bool => $value !== null);
    }
}
