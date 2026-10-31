<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\CostReportBucket;
use Anthropic\Responses\Organization\CostReportResponse;
use Generator;

interface CostReportContract
{
    /**
     * Retrieves the organization's costs in USD, in daily buckets. Part of the legacy Usage and Cost API.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/cost_report/retrieve
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieve(array $parameters): CostReportResponse;

    /**
     * Retrieves every daily bucket of the cost report, page by page: the client follows the cursor until the last
     * page and yields one `CostReportBucket` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, CostReportBucket, mixed, void>
     */
    public function iterate(array $parameters): Generator;
}
