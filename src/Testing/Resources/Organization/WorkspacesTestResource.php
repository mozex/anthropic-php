<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\Workspaces;
use Anthropic\Responses\Organization\WorkspaceListResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class WorkspacesTestResource implements WorkspacesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Workspaces::class;
    }

    public function list(array $parameters = []): WorkspaceListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every workspace, page by page: the client follows the cursor until the last page and yields one
     * `WorkspaceResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (WorkspaceListResponse $page): array => $page->data);
    }

    public function create(array $parameters): WorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $workspaceId): WorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $workspaceId, array $parameters): WorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $workspaceId): WorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function members(): WorkspaceMembersTestResource
    {
        return new WorkspaceMembersTestResource($this->fake);
    }

    public function serviceAccounts(): WorkspaceServiceAccountsTestResource
    {
        return new WorkspaceServiceAccountsTestResource($this->fake);
    }

    public function rateLimits(): WorkspaceRateLimitsTestResource
    {
        return new WorkspaceRateLimitsTestResource($this->fake);
    }
}
