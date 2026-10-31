<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsUsageContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\AnalyticsUsage;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageRow;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class AnalyticsUsageTestResource implements AnalyticsUsageContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return AnalyticsUsage::class;
    }

    public function list(array $parameters): AnalyticsUsageListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every row of the analytics usage, page by page: the client follows the cursor until the last page and
     * yields one `AnalyticsUsageRow` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AnalyticsUsageRow, mixed, void>
     */
    public function iterate(array $parameters): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (AnalyticsUsageListResponse $page): array => $page->data);
    }
}
