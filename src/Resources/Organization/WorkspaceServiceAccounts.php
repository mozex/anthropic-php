<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceServiceAccountsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class WorkspaceServiceAccounts implements WorkspaceServiceAccountsContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the service accounts that are members of a workspace, a page at a time (`page` takes the last page's
     * `nextPage`), without the implicit Default Workspace memberships or archived service accounts.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $workspaceId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse
    {
        $payload = Payload::list(ResourceUri::path('organizations/workspaces', $workspaceId, 'service_accounts'), $parameters);

        /** @var Response<array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every service account that is a member of a workspace, page by page: the client follows the cursor until
     * the last page and yields one `ServiceAccountWorkspaceMemberResponse` at a time. Nothing is requested until you
     * loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountWorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): ServiceAccountWorkspaceMemberListResponse => $this->list($workspaceId, $parameters), fn (ServiceAccountWorkspaceMemberListResponse $page): array => $page->data);
    }

    /**
     * Adds a service account to a workspace: `service_account_id` and `workspace_role` (`workspace_user`,
     * `workspace_restricted_developer`, `workspace_developer` or `workspace_admin`). An explicit member already there
     * gets the new role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $workspaceId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/workspaces', $workspaceId, 'service_accounts'), $parameters);

        /** @var Response<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a service account's membership in a workspace: in the Default Workspace, the implicit one while it
     * has no explicit one. An archived service account is a 404.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/retrieve
     */
    public function retrieve(string $workspaceId, string $serviceAccountId): ServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::retrieve(ResourceUri::path('organizations/workspaces', $workspaceId, 'service_accounts'), $serviceAccountId);

        /** @var Response<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Changes a service account's role in a workspace: `workspace_role`. Only an explicit membership can be updated;
     * to give the implicit Default Workspace one a role, `add()` the service account there.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::modify(ResourceUri::path('organizations/workspaces', $workspaceId, 'service_accounts'), $serviceAccountId, $parameters);

        /** @var Response<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Removes a service account from a workspace. It's idempotent, and it leaves the implicit Default Workspace
     * membership in place.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/remove
     */
    public function remove(string $workspaceId, string $serviceAccountId): DeletedServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::delete(ResourceUri::path('organizations/workspaces', $workspaceId, 'service_accounts'), $serviceAccountId);

        /** @var Response<array{type: string, service_account_id: string, workspace_id: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }
}
