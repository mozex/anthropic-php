<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Generator;

interface AgentsContract
{
    /**
     * Lists the agents, a page at a time (`page` takes the last page's `nextPage`), archived ones only with
     * `include_archived`, and those created within a `created_at` range (`['gte' => ..., 'lte' => ...]`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): AgentListResponse;

    /**
     * Lists every agent, page by page: the client follows the cursor until the last page and yields one
     * `AgentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, AgentResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Creates an agent: `name`, `model` (an ID, or an array of its `id`, `effort`, `speed` and
     * `inference_geo`), and optionally `system`, `description`, `tools` (`agent_toolset_20260401`,
     * `mcp_toolset` and `custom` ones), `mcp_servers`, `skills`, `multiagent` and `metadata`. Create it once and start
     * each session with its ID.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): AgentResponse;

    /**
     * Retrieves an agent: its latest version, or the one asked for with `['version' => 3]`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/retrieve
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieve(string $agentId, array $parameters = []): AgentResponse;

    /**
     * Updates an agent, which makes a new version when something changes. A field left out stays and `null` clears one; a
     * list replaces the stored one whole, while `metadata` merges (a `null` value removes its key), and so does a
     * `multiagent_20261001` block, setting by setting (`['type' => 'disabled']` turns one off). With `version`, the one
     * you last read, the update is refused with a 409 if the agent has changed since.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $agentId, array $parameters): AgentResponse;

    /**
     * Archives an agent, which can't be undone: no new session can use it, and those running go on. An agent can't be
     * deleted.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/archive
     */
    public function archive(string $agentId): AgentResponse;

    /**
     * Lists an agent's versions.
     */
    public function versions(): AgentVersionsContract;
}
