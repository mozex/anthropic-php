<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsCostContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\AnalyticsCost;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsCostRow;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class AnalyticsCostTestResource implements AnalyticsCostContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return AnalyticsCost::class;
    }

    public function list(array $parameters): AnalyticsCostListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every row of the analytics cost, page by page: the client follows the cursor until the last page and
     * yields one `AnalyticsCostRow` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AnalyticsCostRow, mixed, void>
     */
    public function iterate(array $parameters): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (AnalyticsCostListResponse $page): array => $page->data);
    }
}
