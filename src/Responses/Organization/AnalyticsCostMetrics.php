<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * An analytics row's cost, in cents as decimal strings with six decimal places (`'41280.000000'` is $412.80), never
 * floats: `amount` after discounts and before credits, `listAmount` at list prices. `currency` is `USD`. `requests` is
 * null when the request groups by `cost_type` or `token_type`, which split a row's cost but not its requests.
 */
class AnalyticsCostMetrics
{
    /**
     * @param  array{amount: string, currency: string, list_amount: string, requests?: int|null}  $attributes
     */
    private function __construct(
        public readonly string $amount,
        public readonly string $listAmount,
        public readonly string $currency,
        public readonly ?int $requests,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{amount: string, currency: string, list_amount: string, requests?: int|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['amount'],
            $attributes['list_amount'],
            $attributes['currency'],
            $attributes['requests'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{amount: string, currency: string, list_amount: string, requests?: int|null}
     */
    public function toArray(): array
    {
        $result = [
            'amount' => $this->amount,
            'list_amount' => $this->listAmount,
            'currency' => $this->currency,
        ];

        // only when it has a value: the null a cost_type or token_type grouping sends stays as it came
        if ($this->requests !== null) {
            $result['requests'] = $this->requests;
        }

        return array_replace($this->attributes, $result);
    }
}
