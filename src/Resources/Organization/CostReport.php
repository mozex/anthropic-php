<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\CostReportContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\CostReportBucket;
use Anthropic\Responses\Organization\CostReportResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class CostReport implements CostReportContract
{
    use Paginates;
    use Transportable;

    /**
     * Retrieves the organization's costs in USD in daily buckets, a page at a time (`page` takes the last page's
     * `nextPage`): from `starting_at` (RFC 3339, required) to `ending_at`, broken out by `group_by` (`workspace_id`,
     * `description`), `limit` buckets a page (7 by default, up to 31). Priority Tier costs aren't in it. Part of the
     * legacy Usage and Cost API, which stays supported: `analytics()->cost()` is the current one.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/cost_report/retrieve
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieve(array $parameters): CostReportResponse
    {
        $payload = Payload::list('organizations/cost_report', $parameters);

        /** @var Response<array{data: array<int, array{ending_at: string, results: array<int, array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}>, starting_at: string}>, has_more: bool, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return CostReportResponse::from($response->data(), $response->meta());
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
