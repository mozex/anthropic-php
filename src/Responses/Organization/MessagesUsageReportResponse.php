<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Organization\Fakeable;

/**
 * A page of the legacy Messages usage report: `data` its time buckets, oldest first, one per `bucket_width` interval
 * (an interval without usage included, with no results), and `nextPage` the cursor the next call takes as `page`.
 *
 * @implements ResponseContract<array{data: array<int, array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}>
 */
class MessagesUsageReportResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, MessagesUsageBucket>  $data
     * @param  array{data: array<int, array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly bool $hasMore,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(MessagesUsageBucket::from(...), $attributes['data']),
            $attributes['has_more'],
            $attributes['next_page'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'data' => array_map(static fn (MessagesUsageBucket $bucket): array => $bucket->toArray(), $this->data),
            'has_more' => $this->hasMore,
            'next_page' => $this->nextPage,
        ]);
    }
}
