<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\AnalyticsUsageContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageRow;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class AnalyticsUsage implements AnalyticsUsageContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists token usage, one row per combination of the grouped dimensions, a page at a time (`page` takes the last
     * page's `nextPage`): from `starting_at` (RFC 3339, required, no earlier than 2026-01-01 and within the last 456
     * days) to `ending_at` (at most 31 days on, required with `time_bucket_width`), split by `time_bucket_width` (`1d`,
     * `1h` or `1m`) when set, broken out by up to five `group_by` dimensions, filtered by `models`, `workspace_ids`,
     * `api_key_ids`, `actor_ids`, `products` and the other lists, and ordered by `order_by` and `order`. It goes out
     * with the `analytics-usage-cost-2026-08-24` beta, added to the betas you send.
     *
     * @see https://platform.claude.com/docs/en/api/beta/organization/analytics/usage/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters): AnalyticsUsageListResponse
    {
        $payload = Payload::list('organizations/analytics/usage', $parameters)->withBetas([Analytics::BETA]);

        /** @var Response<array{data: array<int, array{ending_at: string, group: array{actor?: array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}|null, actor_type?: string|null, agent_id?: string|null, api_key_id?: string|null, claude_project_id?: string|null, claude_tag_category?: string|null, claude_tag_user_id?: string|null, context_window?: string|null, cost_type?: string|null, deployment_id?: string|null, environment_id?: string|null, inference_geo?: string|null, model?: string|null, organization_id?: string|null, product?: string|null, rbac_group_id?: string|null, service_tier?: string|null, session_id?: string|null, slack_channel_id?: string|null, speed?: string|null, tags?: array<string, array<string, string|null>>|null, token_type?: string|null, user_profile_id?: string|null, workspace_id?: string|null}, starting_at: string, usage: array{cache_creation: array{ephemeral_1h_input_tokens: int, ephemeral_5m_input_tokens: int}, cache_read_input_tokens: int, output_tokens: int, requests?: int|null, server_tool_use: array{web_search_requests: int}, total_tokens: int, uncached_input_tokens: int}}>, data_refreshed_at: ?string, has_more: bool, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return AnalyticsUsageListResponse::from($response->data(), $response->meta());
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
