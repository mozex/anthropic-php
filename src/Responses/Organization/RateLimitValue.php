<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One limit of a rate-limit entry: `type` the limiter (`requests_per_minute`, `input_tokens_per_minute`, ...) and
 * `value` its configured limit.
 */
class RateLimitValue
{
    /**
     * @param  array{type: string, value: int|float}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly int|float $value,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, value: int|float}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['value'],
            $attributes,
        );
    }

    /**
     * @return array{type: string, value: int|float}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'type' => $this->type,
            'value' => $this->value,
        ]);
    }
}
