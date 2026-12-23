<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\AgentsContract;
use Anthropic\Resources\Agents;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class AgentsTestResource implements AgentsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Agents::class;
    }

    public function list(array $parameters = []): AgentListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every agent, page by page: the client follows the cursor until the last page and yields one
     * `AgentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AgentResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (AgentListResponse $page): array => $page->data);
    }

    public function create(array $parameters): AgentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $agentId, array $parameters = []): AgentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $agentId, array $parameters): AgentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $agentId): AgentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function versions(): AgentVersionsTestResource
    {
        return new AgentVersionsTestResource($this->fake);
    }
}
