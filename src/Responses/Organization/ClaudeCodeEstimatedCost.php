<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The estimated cost of one model's Claude Code use: `amount` in the currency's minor units (cents for `USD`), a
 * number, unlike the cost report's decimal strings.
 */
class ClaudeCodeEstimatedCost
{
    /**
     * @param  array{amount: int|float, currency: string}  $attributes
     */
    private function __construct(
        public readonly int|float $amount,
        public readonly string $currency,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{amount: int|float, currency: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['amount'],
            $attributes['currency'],
            $attributes,
        );
    }

    /**
     * @return array{amount: int|float, currency: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'amount' => $this->amount,
            'currency' => $this->currency,
        ]);
    }
}
