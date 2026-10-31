<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Generator;

interface ServiceAccountWorkspacesContract
{
    /**
     * Lists the workspaces a service account is a member of.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $serviceAccountId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse;

    /**
     * Lists every workspace a service account is a member of, page by page: the client follows the cursor until the
     * last page and yields one `ServiceAccountWorkspaceMemberResponse` at a time. Nothing is requested until you loop
     * over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountWorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $serviceAccountId, array $parameters = []): Generator;

    /**
     * Adds a service account to a workspace, with a workspace role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse;

    /**
     * Removes a service account from a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/remove
     */
    public function remove(string $serviceAccountId, string $workspaceId): DeletedServiceAccountWorkspaceMemberResponse;
}
