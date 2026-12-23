<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One row of the analytics cost: the period it covers (`startingAt` inclusive, `endingAt` exclusive, RFC 3339 in
 * UTC; a time bucket's bounds with `time_bucket_width`, else the range rounded down to the hour), the dimension values
 * it's broken out by (`group`, with `costType` and `tokenType` when grouped by them), and its cost (`cost`).
 */
class AnalyticsCostRow
{
    /**
     * @param  array{cost: array{amount: string, currency: string, list_amount: string, requests?: int|null}, ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string}  $attributes
     */
    private function __construct(
        public readonly string $startingAt,
        public readonly string $endingAt,
        public readonly AnalyticsGroup $group,
        public readonly AnalyticsCostMetrics $cost,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{cost: array{amount: string, currency: string, list_amount: string, requests?: int|null}, ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['starting_at'],
            $attributes['ending_at'],
            AnalyticsGroup::from($attributes['group']),
            AnalyticsCostMetrics::from($attributes['cost']),
            $attributes,
        );
    }

    /**
     * @return array{cost: array{amount: string, currency: string, list_amount: string, requests?: int|null}, ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'starting_at' => $this->startingAt,
            'ending_at' => $this->endingAt,
            'group' => $this->group->toArray(),
            'cost' => $this->cost->toArray(),
        ]);
    }
}
