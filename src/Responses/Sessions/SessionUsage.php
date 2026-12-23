<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * What a session has consumed so far, over every model request: its tokens, web searches, the seconds at least one of
 * its threads was running, and `listCost`, all of it at public list prices. `inputTokens` counts the uncached ones
 * only.
 *
 * @phpstan-type SessionUsageShape array{input_tokens?: int|null, output_tokens?: int|null, cache_read_input_tokens?: int|null, cache_creation?: array{ephemeral_1h_input_tokens?: int|null, ephemeral_5m_input_tokens?: int|null}|null, server_tool_use?: array{web_fetch_requests?: int|null, web_search_requests?: int|null}|null, active_seconds?: int|float|null, list_cost?: array{amount: string, currency: string}|null}
 */
class SessionUsage
{
    /**
     * @param  SessionUsageShape  $attributes
     */
    private function __construct(
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
        public readonly ?int $cacheReadInputTokens,
        public readonly ?SessionUsageCacheCreation $cacheCreation,
        public readonly ?SessionUsageServerToolUse $serverToolUse,
        public readonly int|float|null $activeSeconds,
        public readonly ?MonetaryAmount $listCost,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionUsageShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['input_tokens'] ?? null,
            $attributes['output_tokens'] ?? null,
            $attributes['cache_read_input_tokens'] ?? null,
            isset($attributes['cache_creation']) ? SessionUsageCacheCreation::from($attributes['cache_creation']) : null,
            isset($attributes['server_tool_use']) ? SessionUsageServerToolUse::from($attributes['server_tool_use']) : null,
            $attributes['active_seconds'] ?? null,
            isset($attributes['list_cost']) ? MonetaryAmount::from($attributes['list_cost']) : null,
            $attributes,
        );
    }

    /**
     * @return SessionUsageShape
     */
    public function toArray(): array
    {
        $result = [];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->inputTokens !== null) {
            $result['input_tokens'] = $this->inputTokens;
        }

        if ($this->outputTokens !== null) {
            $result['output_tokens'] = $this->outputTokens;
        }

        if ($this->cacheReadInputTokens !== null) {
            $result['cache_read_input_tokens'] = $this->cacheReadInputTokens;
        }

        if ($this->cacheCreation !== null) {
            $result['cache_creation'] = $this->cacheCreation->toArray();
        }

        if ($this->serverToolUse !== null) {
            $result['server_tool_use'] = $this->serverToolUse->toArray();
        }

        if ($this->activeSeconds !== null) {
            $result['active_seconds'] = $this->activeSeconds;
        }

        if ($this->listCost !== null) {
            $result['list_cost'] = $this->listCost->toArray();
        }

        return array_replace($this->attributes, $result);
    }
}
