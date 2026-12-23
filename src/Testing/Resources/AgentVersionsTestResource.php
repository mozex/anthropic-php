<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\AgentVersionsContract;
use Anthropic\Resources\AgentVersions;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class AgentVersionsTestResource implements AgentVersionsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return AgentVersions::class;
    }

    public function list(string $agentId, array $parameters = []): AgentListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every version of an agent, page by page: the client follows the cursor until the last page and yields one
     * `AgentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AgentResponse, mixed, void>
     */
    public function iterate(string $agentId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): AgentListResponse => $this->list($agentId, $parameters), fn (AgentListResponse $page): array => $page->data);
    }
}
