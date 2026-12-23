<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * An amount of money: `amount` a whole number of the currency's minor units as text (`'2500'` is $25.00), so no
 * rounding ever applies to it, and `currency` its code (`USD`).
 *
 * @phpstan-type MonetaryAmountShape array{amount: string, currency: string}
 */
class MonetaryAmount
{
    /**
     * @param  MonetaryAmountShape  $attributes
     */
    private function __construct(
        public readonly string $amount,
        public readonly string $currency,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  MonetaryAmountShape  $attributes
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
     * @return MonetaryAmountShape
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'amount' => $this->amount,
            'currency' => $this->currency,
        ]);
    }
}
