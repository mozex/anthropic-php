<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\RateLimitsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\RateLimitResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class RateLimits implements RateLimitsContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's rate limits, one entry per rate-limit group (a model family, or an API surface such as
     * `batch` or `web_search`), filtered by `group_type` or by `model` (a name or an alias; a model with no limits is a
     * 404). Without `limit` every entry comes in one page; with it, `page` takes the last page's `nextPage`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/rate_limits/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): RateLimitListResponse
    {
        $payload = Payload::list('organizations/rate_limits', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return RateLimitListResponse::from($response->data(), $response->meta());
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
