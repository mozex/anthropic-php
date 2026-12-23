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
 * A page of the Claude Code usage report: `data` one record per actor, terminal, customer type, subscription and local or
 * remote use for the day asked, so an actor's records add up to its day, and `nextPage` the cursor the next call takes as
 * `page`.
 *
 * @implements ResponseContract<array{data: array<int, array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}>, has_more: bool, next_page: ?string}>
 */
class ClaudeCodeUsageReportResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}>, has_more: bool, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, ClaudeCodeUsageRecord>  $data
     * @param  array{data: array<int, array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}>, has_more: bool, next_page: ?string}  $attributes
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
     * @param  array{data: array<int, array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}>, has_more: bool, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(ClaudeCodeUsageRecord::from(...), $attributes['data']),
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
            'data' => array_map(static fn (ClaudeCodeUsageRecord $record): array => $record->toArray(), $this->data),
            'has_more' => $this->hasMore,
            'next_page' => $this->nextPage,
        ]);
    }
}
