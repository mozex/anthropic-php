<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One time bucket of a Messages usage report: `startingAt` (inclusive) and `endingAt` (exclusive) as RFC 3339
 * timestamps, and its `results`, one per combination of the grouped dimensions, or none for a bucket without usage.
 */
class MessagesUsageBucket
{
    /**
     * @param  array<int, MessagesUsageResult>  $results
     * @param  array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}  $attributes
     */
    private function __construct(
        public readonly string $startingAt,
        public readonly string $endingAt,
        public readonly array $results,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['starting_at'],
            $attributes['ending_at'],
            array_map(MessagesUsageResult::from(...), $attributes['results']),
            $attributes,
        );
    }

    /**
     * @return array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'starting_at' => $this->startingAt,
            'ending_at' => $this->endingAt,
            'results' => array_map(static fn (MessagesUsageResult $result): array => $result->toArray(), $this->results),
        ]);
    }
}
