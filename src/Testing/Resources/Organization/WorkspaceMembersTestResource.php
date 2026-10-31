<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceMembersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\WorkspaceMembers;
use Anthropic\Responses\Organization\DeletedWorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceMemberListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class WorkspaceMembersTestResource implements WorkspaceMembersContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return WorkspaceMembers::class;
    }

    public function list(string $workspaceId, array $parameters = []): WorkspaceMemberListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function add(string $workspaceId, array $parameters): WorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $workspaceId, string $userId): WorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $workspaceId, string $userId, array $parameters): WorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function remove(string $workspaceId, string $userId): DeletedWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
