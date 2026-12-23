<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsCostContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsCostRow;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class AnalyticsCost implements AnalyticsCostContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists cost in USD, one row per combination of the grouped dimensions, a page at a time (`page` takes the last
     * page's `nextPage`): from `starting_at` (RFC 3339, required, no earlier than 2026-01-01 and within the last 365
     * days) to `ending_at` (at most 31 days on, required with `time_bucket_width`), split by `time_bucket_width` (`1d`,
     * `1h` or `1m`) when set, broken out by up to five `group_by` dimensions, filtered by `models`, `workspace_ids`,
     * `api_key_ids`, `actor_ids`, `products` and the other lists, and ordered by `order_by` and `order`. It goes out
     * with the `analytics-usage-cost-2026-08-24` beta, added to the betas you send. `group_by` also takes `cost_type`
     * and `token_type`, which split each row by cost component and token type without counting toward `limit`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/analytics/cost/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters): AnalyticsCostListResponse
    {
        $payload = Payload::list('organizations/analytics/cost', $parameters)->withBetas([Analytics::BETA]);

        /** @var Response<array{data: array<int, array{cost: array{amount: string, currency: string, list_amount: string, requests?: int|null}, ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return AnalyticsCostListResponse::from($response->data(), $response->meta());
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
