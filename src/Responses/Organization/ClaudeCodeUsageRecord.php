<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One actor's Claude Code use on one UTC day (`date`, an RFC 3339 timestamp at midnight): who (`actor`), where
 * (`terminalType`, such as `vscode` or `iTerm.app`; `isRemote` for a remote session such as Claude Code on the web,
 * reported apart from local use, and null in a payload from before the field), what they did (`coreMetrics`), how
 * often they accepted each tool's proposals (`toolActions`, keyed by tool, such as `edit_tool`), and each model's
 * tokens and estimated cost (`modelBreakdown`). `customerType` is `api` or `subscription`, and `subscriptionType`
 * (`enterprise` or `team`) is null for an API customer.
 */
class ClaudeCodeUsageRecord
{
    /**
     * @param  array<string, ClaudeCodeToolActions>  $toolActions
     * @param  array<int, ClaudeCodeModelBreakdown>  $modelBreakdown
     * @param  array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $date,
        public readonly ClaudeCodeActor $actor,
        public readonly string $organizationId,
        public readonly string $customerType,
        public readonly ?string $subscriptionType,
        public readonly string $terminalType,
        public readonly ?bool $isRemote,
        public readonly ClaudeCodeCoreMetrics $coreMetrics,
        public readonly array $toolActions,
        public readonly array $modelBreakdown,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['date'],
            ClaudeCodeActor::from($attributes['actor']),
            $attributes['organization_id'],
            $attributes['customer_type'],
            $attributes['subscription_type'] ?? null,
            $attributes['terminal_type'],
            $attributes['is_remote'] ?? null,
            ClaudeCodeCoreMetrics::from($attributes['core_metrics']),
            array_map(ClaudeCodeToolActions::from(...), $attributes['tool_actions']),
            array_map(ClaudeCodeModelBreakdown::from(...), $attributes['model_breakdown']),
            $attributes,
        );
    }

    /**
     * @return array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}
     */
    public function toArray(): array
    {
        $result = [
            'date' => $this->date,
            'actor' => $this->actor->toArray(),
            'organization_id' => $this->organizationId,
            'customer_type' => $this->customerType,
            'terminal_type' => $this->terminalType,
            'core_metrics' => $this->coreMetrics->toArray(),
            'tool_actions' => array_map(static fn (ClaudeCodeToolActions $actions): array => $actions->toArray(), $this->toolActions),
            'model_breakdown' => array_map(static fn (ClaudeCodeModelBreakdown $model): array => $model->toArray(), $this->modelBreakdown),
        ];

        // each only when the API sent it: an older payload lacks is_remote, and an API customer's null stays as it came
        if ($this->isRemote !== null) {
            $result['is_remote'] = $this->isRemote;
        }

        if ($this->subscriptionType !== null) {
            $result['subscription_type'] = $this->subscriptionType;
        }

        return array_replace($this->attributes, $result);
    }
}
