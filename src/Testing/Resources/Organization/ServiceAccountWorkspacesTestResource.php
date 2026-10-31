<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ServiceAccountWorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\ServiceAccountWorkspaces;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class ServiceAccountWorkspacesTestResource implements ServiceAccountWorkspacesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return ServiceAccountWorkspaces::class;
    }

    public function list(string $serviceAccountId, array $parameters = []): ServiceAccountWorkspaceMemberListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function add(string $serviceAccountId, array $parameters): ServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function remove(string $serviceAccountId, string $workspaceId): DeletedServiceAccountWorkspaceMemberResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
