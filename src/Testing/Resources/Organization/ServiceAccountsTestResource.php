<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ServiceAccountsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\ServiceAccounts;
use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class ServiceAccountsTestResource implements ServiceAccountsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return ServiceAccounts::class;
    }

    public function list(array $parameters = []): ServiceAccountListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every service account, page by page: the client follows the cursor until the last page and yields one
     * `ServiceAccountResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (ServiceAccountListResponse $page): array => $page->data);
    }

    public function create(array $parameters): ServiceAccountResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $serviceAccountId): ServiceAccountResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $serviceAccountId, array $parameters): ServiceAccountResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $serviceAccountId): ServiceAccountResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function workspaces(): ServiceAccountWorkspacesTestResource
    {
        return new ServiceAccountWorkspacesTestResource($this->fake);
    }
}
