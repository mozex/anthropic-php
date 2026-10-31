<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\RateLimitsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\RateLimits;
use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\RateLimitResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class RateLimitsTestResource implements RateLimitsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return RateLimits::class;
    }

    public function list(array $parameters = []): RateLimitListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every rate-limit entry, page by page: the client follows the cursor until the last page and yields one
     * `RateLimitResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, RateLimitResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (RateLimitListResponse $page): array => $page->data);
    }
}
