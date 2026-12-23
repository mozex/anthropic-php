<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * A session's budget: at `maxListCost`, what it consumed at public list prices, the session stops and goes idle.
 *
 * @phpstan-type SessionBudgetShape array{type: string, max_list_cost: array{amount: string, currency: string}}
 */
class SessionBudget
{
    /**
     * @param  SessionBudgetShape  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly MonetaryAmount $maxListCost,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionBudgetShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            MonetaryAmount::from($attributes['max_list_cost']),
            $attributes,
        );
    }

    /**
     * @return SessionBudgetShape
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'type' => $this->type,
            'max_list_cost' => $this->maxListCost->toArray(),
        ]);
    }
}
