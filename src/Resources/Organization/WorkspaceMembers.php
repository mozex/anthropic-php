<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceMembersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedWorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceMemberListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class WorkspaceMembers implements WorkspaceMembersContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists a workspace's members, a page at a time (`after_id` takes the last page's `lastId`).
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): WorkspaceMemberListResponse
    {
        $payload = Payload::list(ResourceUri::path('organizations/workspaces', $workspaceId, 'members'), $parameters);

        /** @var Response<array{data: array<int, array{type: string, user_id: string, workspace_id: string, workspace_role: string}>, first_id: ?string, last_id: ?string, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceMemberListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every member of a workspace, page by page: the client follows the cursor until the last page and yields
     * one `WorkspaceMemberResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): WorkspaceMemberListResponse => $this->list($workspaceId, $parameters), fn (WorkspaceMemberListResponse $page): array => $page->data);
    }

    /**
     * Adds a member of the organization to a workspace: `user_id` and `workspace_role` (`workspace_user`,
     * `workspace_restricted_developer`, `workspace_developer` or `workspace_admin`; `workspace_billing` comes only with
     * the organization's billing role).
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $workspaceId, array $parameters): WorkspaceMemberResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/workspaces', $workspaceId, 'members'), $parameters);

        /** @var Response<array{type: string, user_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a member of a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/retrieve
     */
    public function retrieve(string $workspaceId, string $userId): WorkspaceMemberResponse
    {
        $payload = Payload::retrieve(ResourceUri::path('organizations/workspaces', $workspaceId, 'members'), $userId);

        /** @var Response<array{type: string, user_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a member's workspace role: `workspace_role`. An organization admin's or billing member's workspace role
     * follows their organization role, so it can't be changed while they hold it.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $userId, array $parameters): WorkspaceMemberResponse
    {
        $payload = Payload::modify(ResourceUri::path('organizations/workspaces', $workspaceId, 'members'), $userId, $parameters);

        /** @var Response<array{type: string, user_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Removes a member from a workspace, leaving them in the organization. An organization admin or billing member
     * can't be removed while they hold that organization role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/members/remove
     */
    public function remove(string $workspaceId, string $userId): DeletedWorkspaceMemberResponse
    {
        $payload = Payload::delete(ResourceUri::path('organizations/workspaces', $workspaceId, 'members'), $userId);

        /** @var Response<array{type: string, user_id: string, workspace_id: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedWorkspaceMemberResponse::from($response->data(), $response->meta());
    }
}
