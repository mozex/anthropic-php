<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One usage item of a Messages usage report's time bucket: the token counts, and the dimensions it's grouped by. A
 * dimension is null unless the report is grouped by it (`group_by`), and `apiKeyId` is null for the Console's usage,
 * `accountId` for requests not made through OAuth, `workspaceId` for the Default Workspace.
 */
class MessagesUsageResult
{
    /**
     * @param  array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly int $uncachedInputTokens,
        public readonly UsageCacheCreation $cacheCreation,
        public readonly int $cacheReadInputTokens,
        public readonly int $outputTokens,
        public readonly UsageServerToolUse $serverToolUse,
        public readonly ?string $accountId,
        public readonly ?string $apiKeyId,
        public readonly ?string $serviceAccountId,
        public readonly ?string $workspaceId,
        public readonly ?string $model,
        public readonly ?string $serviceTier,
        public readonly ?string $contextWindow,
        public readonly ?string $inferenceGeo,
        public readonly ?string $speed,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['uncached_input_tokens'],
            UsageCacheCreation::from($attributes['cache_creation']),
            $attributes['cache_read_input_tokens'],
            $attributes['output_tokens'],
            UsageServerToolUse::from($attributes['server_tool_use']),
            $attributes['account_id'] ?? null,
            $attributes['api_key_id'] ?? null,
            $attributes['service_account_id'] ?? null,
            $attributes['workspace_id'] ?? null,
            $attributes['model'] ?? null,
            $attributes['service_tier'] ?? null,
            $attributes['context_window'] ?? null,
            $attributes['inference_geo'] ?? null,
            $attributes['speed'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}
     */
    public function toArray(): array
    {
        $result = [
            'uncached_input_tokens' => $this->uncachedInputTokens,
            'cache_creation' => $this->cacheCreation->toArray(),
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
            'output_tokens' => $this->outputTokens,
            'server_tool_use' => $this->serverToolUse->toArray(),
        ];

        // each dimension only when it has a value: the null an ungrouped report sends stays as it came
        $dimensions = [
            'account_id' => $this->accountId,
            'api_key_id' => $this->apiKeyId,
            'service_account_id' => $this->serviceAccountId,
            'workspace_id' => $this->workspaceId,
            'model' => $this->model,
            'service_tier' => $this->serviceTier,
            'context_window' => $this->contextWindow,
            'inference_geo' => $this->inferenceGeo,
            'speed' => $this->speed,
        ];

        foreach ($dimensions as $key => $value) {
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        return array_replace($this->attributes, $result);
    }
}
