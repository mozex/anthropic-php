<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\WorkspaceListResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Generator;

interface WorkspacesContract
{
    /**
     * Lists the organization's workspaces.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): WorkspaceListResponse;

    /**
     * Lists every workspace, page by page: the client follows the cursor until the last page and yields one
     * `WorkspaceResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Creates a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): WorkspaceResponse;

    /**
     * Retrieves a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/retrieve
     */
    public function retrieve(string $workspaceId): WorkspaceResponse;

    /**
     * Updates a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, array $parameters): WorkspaceResponse;

    /**
     * Archives a workspace, for good.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/archive
     */
    public function archive(string $workspaceId): WorkspaceResponse;

    /**
     * Lists, adds, retrieves, updates and removes a workspace's members.
     */
    public function members(): WorkspaceMembersContract;

    /**
     * Lists, adds, retrieves, updates and removes a workspace's service accounts. These calls take an `org:admin`
     * OAuth token, never an Admin API key.
     */
    public function serviceAccounts(): WorkspaceServiceAccountsContract;

    /**
     * Lists a workspace's rate limits and sets its overrides.
     */
    public function rateLimits(): WorkspaceRateLimitsContract;
}
