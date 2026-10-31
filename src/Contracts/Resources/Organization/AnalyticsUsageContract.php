<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageRow;
use Generator;

interface AnalyticsUsageContract
{
    /**
     * Lists token usage across a date range, one row per combination of the grouped dimensions.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/analytics/usage/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters): AnalyticsUsageListResponse;

    /**
     * Lists every row of the analytics usage, page by page: the client follows the cursor until the last page and
     * yields one `AnalyticsUsageRow` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AnalyticsUsageRow, mixed, void>
     */
    public function iterate(array $parameters): Generator;
}
