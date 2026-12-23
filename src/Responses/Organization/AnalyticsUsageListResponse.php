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
 * A page of the analytics usage: `data` its rows, in the order `order_by` and `order` set, `dataRefreshedAt` the
 * export it was served from (usage after it is missing or partial; null, with no rows, when no export covers the range
 * yet), and `nextPage` the cursor the next call takes as `page`, which can expire once the data refreshes (a 410).
 *
 * @implements ResponseContract<array{data: array<int, array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}>
 */
class AnalyticsUsageListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, AnalyticsUsageRow>  $data
     * @param  array{data: array<int, array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $dataRefreshedAt,
        public readonly bool $hasMore,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(AnalyticsUsageRow::from(...), $attributes['data']),
            $attributes['data_refreshed_at'],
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
            'data' => array_map(static fn (AnalyticsUsageRow $row): array => $row->toArray(), $this->data),
            'data_refreshed_at' => $this->dataRefreshedAt,
            'has_more' => $this->hasMore,
            'next_page' => $this->nextPage,
        ]);
    }
}
