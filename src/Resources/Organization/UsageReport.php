<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\UsageReportContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\ClaudeCodeUsageRecord;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\MessagesUsageBucket;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class UsageReport implements UsageReportContract
{
    use Paginates;
    use Transportable;

    /**
     * Retrieves the organization's Messages API usage in time buckets, a page at a time (`page` takes the last page's
     * `nextPage`): from `starting_at` (RFC 3339, required) to `ending_at`, `bucket_width` `1d` (the default), `1h` or
     * `1m`, broken out by `group_by` and filtered by `models`, `workspace_ids`, `api_key_ids`, `service_tiers` and the
     * other lists. Part of the legacy Usage and Cost API, which stays supported: `analytics()->usage()` is the current
     * one.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_messages
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieveMessages(array $parameters): MessagesUsageReportResponse
    {
        $payload = Payload::list('organizations/usage_report/messages', $parameters);

        /** @var Response<array{data: array<int, array{ending_at: string, results: array<int, array{account_id?: string|null, api_key_id?: string|null, cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, context_window?: string|null, inference_geo?: string|null, model?: string|null, output_tokens: int, server_tool_use: array{web_search_requests: int}, service_account_id?: string|null, service_tier?: string|null, speed?: string|null, uncached_input_tokens: int, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return MessagesUsageReportResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves every time bucket of the Messages usage report, page by page: the client follows the cursor until the
     * last page and yields one `MessagesUsageBucket` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, MessagesUsageBucket, mixed, void>
     */
    public function iterateMessages(array $parameters): Generator
    {
        return $this->paginate($parameters, $this->retrieveMessages(...), fn (MessagesUsageReportResponse $page): array => $page->data);
    }

    /**
     * Retrieves the organization's Claude Code usage for one UTC day, one record per actor, terminal, customer type,
     * subscription and local or remote use, a page at a time (`page` takes the last page's `nextPage`): `starting_at`
     * the day as `YYYY-MM-DD` (required), `limit` the records per page (20 by default, up to 1000).
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_claude_code
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieveClaudeCode(array $parameters): ClaudeCodeUsageReportResponse
    {
        $payload = Payload::list('organizations/usage_report/claude_code', $parameters);

        /** @var Response<array{data: array<int, array{actor: array{type: string, email_address?: string, api_key_name?: string}, core_metrics: array{commits_by_claude_code: int, lines_of_code: array{added: int, removed: int}, num_sessions: int, pull_requests_by_claude_code: int}, customer_type: string, date: string, is_remote?: bool, model_breakdown: array<int, array{estimated_cost: array{amount: int|float, currency: string}, model: string, tokens: array{cache_creation: int, cache_read: int, input: int, output: int}}>, organization_id: string, terminal_type: string, tool_actions: array<string, array{accepted: int, rejected: int}>, subscription_type?: string|null}>, has_more: bool, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ClaudeCodeUsageReportResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves every record of the Claude Code usage report, page by page: the client follows the cursor until the
     * last page and yields one `ClaudeCodeUsageRecord` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ClaudeCodeUsageRecord, mixed, void>
     */
    public function iterateClaudeCode(array $parameters): Generator
    {
        return $this->paginate($parameters, $this->retrieveClaudeCode(...), fn (ClaudeCodeUsageReportResponse $page): array => $page->data);
    }
}
