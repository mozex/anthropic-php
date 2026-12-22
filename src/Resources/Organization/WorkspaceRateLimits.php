<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceRateLimitsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\WorkspaceRateLimitListResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class WorkspaceRateLimits implements WorkspaceRateLimitsContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists a workspace's rate limits, one entry per rate-limit group: by default only the groups and limiter types it
     * overrides (a group or a type not listed inherits the organization's value), and with `include_inherited` every
     * group it can use that has organization limits, each value's `source` saying which it is. `group_type` keeps one
     * kind of group. Without `limit` every entry comes in one page; with it, `page` takes the last page's `nextPage`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/rate_limits/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): WorkspaceRateLimitListResponse
    {
        $payload = Payload::list(ResourceUri::path('organizations/workspaces', $workspaceId, 'rate_limits'), $parameters);

        /** @var Response<array{data: array<int, array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceRateLimitListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every rate-limit entry of a workspace, page by page: the client follows the cursor until the last page
     * and yields one `WorkspaceRateLimitResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceRateLimitResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): WorkspaceRateLimitListResponse => $this->list($workspaceId, $parameters), fn (WorkspaceRateLimitListResponse $page): array => $page->data);
    }

    /**
     * Sets or clears a workspace's overrides for one rate-limit group, the organization entry's `id` (or a workspace
     * entry's `rateLimitId`): `limits`, a list of `type` and `value`, where an integer sets that limiter's override and
     * `null` clears it. Types not named keep their values. It answers the group's entry with the change applied, which
     * takes effect within about an hour.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/rate_limits/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $rateLimitId, array $parameters): WorkspaceRateLimitResponse
    {
        $payload = Payload::modify(ResourceUri::path('organizations/workspaces', $workspaceId, 'rate_limits'), $rateLimitId, $parameters);

        /** @var Response<array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceRateLimitResponse::from($response->data(), $response->meta());
    }
}
