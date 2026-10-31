<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedWorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceMemberListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Generator;

interface WorkspaceMembersContract
{
    /**
     * Lists a workspace's members.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): WorkspaceMemberListResponse;

    /**
     * Lists every member of a workspace, page by page: the client follows the cursor until the last page and yields
     * one `WorkspaceMemberResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator;

    /**
     * Adds a member of the organization to a workspace, with a workspace role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $workspaceId, array $parameters): WorkspaceMemberResponse;

    /**
     * Retrieves a member of a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/retrieve
     */
    public function retrieve(string $workspaceId, string $userId): WorkspaceMemberResponse;

    /**
     * Updates a member's workspace role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $userId, array $parameters): WorkspaceMemberResponse;

    /**
     * Removes a member from a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/remove
     */
    public function remove(string $workspaceId, string $userId): DeletedWorkspaceMemberResponse;
}
