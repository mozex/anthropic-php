<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceServiceAccountsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\WorkspaceServiceAccounts;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class WorkspaceServiceAccountsTestResource implements WorkspaceServiceAccountsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return WorkspaceServiceAccounts::class;
    }

    public function list(string $workspaceId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function add(string $workspaceId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $workspaceId, string $serviceAccountId): ServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $workspaceId, string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function remove(string $workspaceId, string $serviceAccountId): DeletedServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
