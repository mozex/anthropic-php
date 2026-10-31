<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\UsageReportContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\UsageReport;
use Anthropic\Responses\Organization\ClaudeCodeUsageRecord;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\MessagesUsageBucket;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class UsageReportTestResource implements UsageReportContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return UsageReport::class;
    }

    public function retrieveMessages(array $parameters): MessagesUsageReportResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function retrieveClaudeCode(array $parameters): ClaudeCodeUsageReportResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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
