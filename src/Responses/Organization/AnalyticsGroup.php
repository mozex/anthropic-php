<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The dimension values an analytics row is broken out by. Each is null unless the request groups by it (`group_by`),
 * and a grouped one can be null too, on a row that has no value for it (`model` on code execution, for one).
 * `costType` and `tokenType` are the cost endpoint's: the usage endpoint never sends them. `actor` is the identity the
 * usage is attributed to, and `actorType` the kind of identity (`actor`'s `type`), set only when grouped by
 * `actor_type`. `claudeProjectId` and `tags` are Claude Enterprise's: a tag's value under its namespace and key
 * (`$group->tags['claude_project']['cost_code']`), null for usage without one. `organizationId` is the child organization,
 * on a parent organization's report.
 */
class AnalyticsGroup
{
    /**
     * @param  array<string, array<string, string|null>>|null  $tags
     * @param  array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly ?AnalyticsActor $actor,
        public readonly ?string $actorType,
        public readonly ?string $apiKeyId,
        public readonly ?string $workspaceId,
        public readonly ?string $model,
        public readonly ?string $product,
        public readonly ?string $serviceTier,
        public readonly ?string $contextWindow,
        public readonly ?string $inferenceGeo,
        public readonly ?string $speed,
        public readonly ?string $costType,
        public readonly ?string $tokenType,
        public readonly ?string $userProfileId,
        public readonly ?string $rbacGroupId,
        public readonly ?string $agentId,
        public readonly ?string $environmentId,
        public readonly ?string $deploymentId,
        public readonly ?string $sessionId,
        public readonly ?string $slackChannelId,
        public readonly ?string $claudeTagCategory,
        public readonly ?string $claudeTagUserId,
        public readonly ?string $claudeProjectId,
        public readonly ?string $organizationId,
        public readonly ?array $tags,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            isset($attributes['actor']) ? AnalyticsActor::from($attributes['actor']) : null,
            $attributes['actor_type'] ?? null,
            $attributes['api_key_id'] ?? null,
            $attributes['workspace_id'] ?? null,
            $attributes['model'] ?? null,
            $attributes['product'] ?? null,
            $attributes['service_tier'] ?? null,
            $attributes['context_window'] ?? null,
            $attributes['inference_geo'] ?? null,
            $attributes['speed'] ?? null,
            $attributes['cost_type'] ?? null,
            $attributes['token_type'] ?? null,
            $attributes['user_profile_id'] ?? null,
            $attributes['rbac_group_id'] ?? null,
            $attributes['agent_id'] ?? null,
            $attributes['environment_id'] ?? null,
            $attributes['deployment_id'] ?? null,
            $attributes['session_id'] ?? null,
            $attributes['slack_channel_id'] ?? null,
            $attributes['claude_tag_category'] ?? null,
            $attributes['claude_tag_user_id'] ?? null,
            $attributes['claude_project_id'] ?? null,
            $attributes['organization_id'] ?? null,
            $attributes['tags'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}
     */
    public function toArray(): array
    {
        $result = [];

        // each only when it has a value: the null of a dimension not grouped by stays as it came, and the usage
        // endpoint's rows gain no cost_type or token_type
        $dimensions = [
            'actor_type' => $this->actorType,
            'api_key_id' => $this->apiKeyId,
            'workspace_id' => $this->workspaceId,
            'model' => $this->model,
            'product' => $this->product,
            'service_tier' => $this->serviceTier,
            'context_window' => $this->contextWindow,
            'inference_geo' => $this->inferenceGeo,
            'speed' => $this->speed,
            'cost_type' => $this->costType,
            'token_type' => $this->tokenType,
            'user_profile_id' => $this->userProfileId,
            'rbac_group_id' => $this->rbacGroupId,
            'agent_id' => $this->agentId,
            'environment_id' => $this->environmentId,
            'deployment_id' => $this->deploymentId,
            'session_id' => $this->sessionId,
            'slack_channel_id' => $this->slackChannelId,
            'claude_tag_category' => $this->claudeTagCategory,
            'claude_tag_user_id' => $this->claudeTagUserId,
            'claude_project_id' => $this->claudeProjectId,
            'organization_id' => $this->organizationId,
        ];

        foreach ($dimensions as $key => $value) {
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        if ($this->tags !== null) {
            $result['tags'] = $this->tags;
        }

        if ($this->actor !== null) {
            $result['actor'] = $this->actor->toArray();
        }

        return array_replace($this->attributes, $result);
    }
}
