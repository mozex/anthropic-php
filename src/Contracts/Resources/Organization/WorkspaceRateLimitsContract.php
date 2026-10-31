<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\WorkspaceRateLimitListResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Generator;

interface WorkspaceRateLimitsContract
{
    /**
     * Lists a workspace's rate limits, one entry per rate-limit group.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/rate_limits/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): WorkspaceRateLimitListResponse;

    /**
     * Lists every rate-limit entry of a workspace, page by page: the client follows the cursor until the last page
     * and yields one `WorkspaceRateLimitResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceRateLimitResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator;

    /**
     * Sets or clears a workspace's rate-limit overrides for one rate-limit group.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/rate_limits/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $rateLimitId, array $parameters): WorkspaceRateLimitResponse;
}
