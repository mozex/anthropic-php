<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Generator;

interface AgentVersionsContract
{
    /**
     * Lists an agent's versions, each the agent as that version has it, a page at a time (`page` takes the last page's
     * `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/versions/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $agentId, array $parameters = []): AgentListResponse;

    /**
     * Lists every version of an agent, page by page: the client follows the cursor until the last page and yields one
     * `AgentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AgentResponse, mixed, void>
     */
    public function iterate(string $agentId, array $parameters = []): Generator;
}
