<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The input tokens written to the prompt cache, by the cache entry's lifetime: one hour or five minutes.
 */
class UsageCacheCreation
{
    /**
     * @param  array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}  $attributes
     */
    private function __construct(
        public readonly int $ephemeral1hInputTokens,
        public readonly int $ephemeral5mInputTokens,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['ephemeral_1h_input_tokens'],
            $attributes['ephemeral_5m_input_tokens'],
            $attributes,
        );
    }

    /**
     * @return array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'ephemeral_1h_input_tokens' => $this->ephemeral1hInputTokens,
            'ephemeral_5m_input_tokens' => $this->ephemeral5mInputTokens,
        ]);
    }
}
