<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Generator;

interface WorkspaceServiceAccountsContract
{
    /**
     * Lists the service accounts that are members of a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse;

    /**
     * Lists every service account that is a member of a workspace, page by page: the client follows the cursor until
     * the last page and yields one `ServiceAccountWorkspaceMemberResponse` at a time. Nothing is requested until you
     * loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountWorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator;

    /**
     * Adds a service account to a workspace, with a workspace role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $workspaceId, array $parameters): ServiceAccountWorkspaceMemberResponse;

    /**
     * Retrieves a service account's membership in a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/retrieve
     */
    public function retrieve(string $workspaceId, string $serviceAccountId): ServiceAccountWorkspaceMemberResponse;

    /**
     * Changes a service account's role in a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse;

    /**
     * Removes a service account from a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/remove
     */
    public function remove(string $workspaceId, string $serviceAccountId): DeletedServiceAccountWorkspaceMemberResponse;
}
