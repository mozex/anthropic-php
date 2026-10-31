<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One model's share of an actor's Claude Code day: its `tokens` and `estimatedCost`.
 */
class ClaudeCodeModelBreakdown
{
    /**
     * @param  array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}  $attributes
     */
    private function __construct(
        public readonly string $model,
        public readonly ClaudeCodeModelTokens $tokens,
        public readonly ClaudeCodeEstimatedCost $estimatedCost,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['model'],
            ClaudeCodeModelTokens::from($attributes['tokens']),
            ClaudeCodeEstimatedCost::from($attributes['estimated_cost']),
            $attributes,
        );
    }

    /**
     * @return array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'model' => $this->model,
            'tokens' => $this->tokens->toArray(),
            'estimated_cost' => $this->estimatedCost->toArray(),
        ]);
    }
}
