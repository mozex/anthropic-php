<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationRuleWorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\FederationRuleWorkspaces;
use Anthropic\Responses\Organization\DeletedFederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class FederationRuleWorkspacesTestResource implements FederationRuleWorkspacesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return FederationRuleWorkspaces::class;
    }

    public function list(string $federationRuleId, array $parameters = []): FederationRuleWorkspaceListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every workspace a federation rule is enabled for, page by page: the client follows the cursor until the
     * last page and yields one `FederationRuleWorkspaceResponse` at a time. Nothing is requested until you loop over
     * it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleWorkspaceResponse, mixed, void>
     */
    public function iterate(string $federationRuleId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): FederationRuleWorkspaceListResponse => $this->list($federationRuleId, $parameters), fn (FederationRuleWorkspaceListResponse $page): array => $page->data);
    }

    public function add(string $federationRuleId, array $parameters): FederationRuleWorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function remove(string $federationRuleId, string $workspaceId): DeletedFederationRuleWorkspaceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
