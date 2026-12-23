<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One row of the analytics usage: the period it covers (`startingAt` inclusive, `endingAt` exclusive, RFC 3339 in
 * UTC; a time bucket's bounds with `time_bucket_width`, else the range rounded down to the hour), the dimension values
 * it's broken out by (`group`), and its token counts (`usage`).
 */
class AnalyticsUsageRow
{
    /**
     * @param  array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}  $attributes
     */
    private function __construct(
        public readonly string $startingAt,
        public readonly string $endingAt,
        public readonly AnalyticsGroup $group,
        public readonly AnalyticsUsageMetrics $usage,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['starting_at'],
            $attributes['ending_at'],
            AnalyticsGroup::from($attributes['group']),
            AnalyticsUsageMetrics::from($attributes['usage']),
            $attributes,
        );
    }

    /**
     * @return array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'starting_at' => $this->startingAt,
            'ending_at' => $this->endingAt,
            'group' => $this->group->toArray(),
            'usage' => $this->usage->toArray(),
        ]);
    }
}
