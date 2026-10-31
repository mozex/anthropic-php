<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationRulesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\FederationRules;
use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class FederationRulesTestResource implements FederationRulesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return FederationRules::class;
    }

    public function list(array $parameters = []): FederationRuleListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every federation rule, page by page: the client follows the cursor until the last page and yields one
     * `FederationRuleResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (FederationRuleListResponse $page): array => $page->data);
    }

    public function create(array $parameters): FederationRuleResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $federationRuleId): FederationRuleResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $federationRuleId, array $parameters): FederationRuleResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $federationRuleId): FederationRuleResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function workspaces(): FederationRuleWorkspacesTestResource
    {
        return new FederationRuleWorkspacesTestResource($this->fake);
    }
}
