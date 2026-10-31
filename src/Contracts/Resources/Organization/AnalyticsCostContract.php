<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsCostRow;
use Generator;

interface AnalyticsCostContract
{
    /**
     * Lists cost in USD across a date range, one row per combination of the grouped dimensions.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/analytics/cost/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters): AnalyticsCostListResponse;

    /**
     * Lists every row of the analytics cost, page by page: the client follows the cursor until the last page and
     * yields one `AnalyticsCostRow` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AnalyticsCostRow, mixed, void>
     */
    public function iterate(array $parameters): Generator;
}
