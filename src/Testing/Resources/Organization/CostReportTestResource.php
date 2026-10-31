<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\CostReportContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\CostReport;
use Anthropic\Responses\Organization\CostReportBucket;
use Anthropic\Responses\Organization\CostReportResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class CostReportTestResource implements CostReportContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return CostReport::class;
    }

    public function retrieve(array $parameters): CostReportResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Retrieves every daily bucket of the cost report, page by page: the client follows the cursor until the last
     * page and yields one `CostReportBucket` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, CostReportBucket, mixed, void>
     */
    public function iterate(array $parameters): Generator
    {
        return $this->paginate($parameters, $this->retrieve(...), fn (CostReportResponse $page): array => $page->data);
    }
}
