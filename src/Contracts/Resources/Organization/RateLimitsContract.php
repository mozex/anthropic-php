<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\RateLimitResponse;
use Generator;

interface RateLimitsContract
{
    /**
     * Lists the organization's rate limits, one entry per rate-limit group.
     *
     * @see https://platform.claude.com/docs/en/api/organization/rate_limits/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): RateLimitListResponse;

    /**
     * Lists every rate-limit entry, page by page: the client follows the cursor until the last page and yields one
     * `RateLimitResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, RateLimitResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;
}
