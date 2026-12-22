<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ServiceAccountWorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class ServiceAccountWorkspaces implements ServiceAccountWorkspacesContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the workspaces a service account is a member of, a page at a time (`page` takes the last page's
     * `nextPage`). The implicit Default Workspace membership comes first while the service account has no explicit
     * one there, and an archived service account has none.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $serviceAccountId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse
    {
        $payload = Payload::list(ResourceUri::path('organizations/service_accounts', $serviceAccountId, 'workspaces'), $parameters);

        /** @var Response<array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every workspace a service account is a member of, page by page: the client follows the cursor until the
     * last page and yields one `ServiceAccountWorkspaceMemberResponse` at a time. Nothing is requested until you loop
     * over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountWorkspaceMemberResponse, mixed, void>
     */
    public function iterate(string $serviceAccountId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): ServiceAccountWorkspaceMemberListResponse => $this->list($serviceAccountId, $parameters), fn (ServiceAccountWorkspaceMemberListResponse $page): array => $page->data);
    }

    /**
     * Adds a service account to a workspace: `workspace_id` and `workspace_role` (`workspace_user`,
     * `workspace_restricted_developer`, `workspace_developer` or `workspace_admin`). An explicit member already there
     * gets the new role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/service_accounts', $serviceAccountId, 'workspaces'), $parameters);

        /** @var Response<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }

    /**
     * Removes a service account from a workspace. It's idempotent, and it leaves the implicit Default Workspace
     * membership in place.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/workspaces/remove
     */
    public function remove(string $serviceAccountId, string $workspaceId): DeletedServiceAccountWorkspaceMemberResponse
    {
        $payload = Payload::delete(ResourceUri::path('organizations/service_accounts', $serviceAccountId, 'workspaces'), $workspaceId);

        /** @var Response<array{type: string, service_account_id: string, workspace_id: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedServiceAccountWorkspaceMemberResponse::from($response->data(), $response->meta());
    }
}
