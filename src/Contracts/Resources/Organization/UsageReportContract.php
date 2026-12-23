<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\ClaudeCodeUsageRecord;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\MessagesUsageBucket;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Generator;

interface UsageReportContract
{
    /**
     * Retrieves the organization's Messages API usage, in time buckets. Part of the legacy Usage and Cost API.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_messages
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieveMessages(array $parameters): MessagesUsageReportResponse;

    /**
     * Retrieves every time bucket of the Messages usage report, page by page: the client follows the cursor until the
     * last page and yields one `MessagesUsageBucket` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, MessagesUsageBucket, mixed, void>
     */
    public function iterateMessages(array $parameters): Generator;

    /**
     * Retrieves the organization's Claude Code usage for one day, one record per actor, terminal, customer type,
     * subscription and local or remote use.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_claude_code
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieveClaudeCode(array $parameters): ClaudeCodeUsageReportResponse;

    /**
     * Retrieves every record of the Claude Code usage report, page by page: the client follows the cursor until the
     * last page and yields one `ClaudeCodeUsageRecord` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ClaudeCodeUsageRecord, mixed, void>
     */
    public function iterateClaudeCode(array $parameters): Generator;
}
