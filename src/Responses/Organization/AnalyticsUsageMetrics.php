<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * An analytics row's token usage: the uncached input, cache writes and reads, output, `totalTokens` across every
 * type (what the default `order_by` ranks), the server tools' use, and `requests` (for code execution, its execution
 * spans; null when the count isn't sent).
 */
class AnalyticsUsageMetrics
{
    /**
     * @param  array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}  $attributes
     */
    private function __construct(
        public readonly int $uncachedInputTokens,
        public readonly UsageCacheCreation $cacheCreation,
        public readonly int $cacheReadInputTokens,
        public readonly int $outputTokens,
        public readonly int $totalTokens,
        public readonly UsageServerToolUse $serverToolUse,
        public readonly ?int $requests,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['uncached_input_tokens'],
            UsageCacheCreation::from($attributes['cache_creation']),
            $attributes['cache_read_input_tokens'],
            $attributes['output_tokens'],
            $attributes['total_tokens'],
            UsageServerToolUse::from($attributes['server_tool_use']),
            $attributes['requests'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}
     */
    public function toArray(): array
    {
        $result = [
            'uncached_input_tokens' => $this->uncachedInputTokens,
            'cache_creation' => $this->cacheCreation->toArray(),
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
            'server_tool_use' => $this->serverToolUse->toArray(),
        ];

        // only when it has a value: a null the API sent stays as it came
        if ($this->requests !== null) {
            $result['requests'] = $this->requests;
        }

        return array_replace($this->attributes, $result);
    }
}
