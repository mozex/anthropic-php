<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\AgentsContract;
use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

/**
 * @phpstan-import-type AgentShape from AgentResponse
 * @phpstan-import-type AgentListShape from AgentListResponse
 */
class Agents implements AgentsContract
{
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists the agents, a page at a time (`page` takes the last page's `nextPage`), archived ones only with
     * `include_archived`, and those created within a `created_at` range (`['gte' => ..., 'lte' => ...]`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): AgentListResponse
    {
        $payload = Payload::list('agents', $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentListResponse::from($response->data(), $response->meta());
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
    public function create(array $parameters): AgentResponse
    {
        $payload = Payload::create('agents', self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves an agent: its latest version, or the one asked for with `['version' => 3]`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/retrieve
     *
     * @param  array<string, mixed>  $parameters
     */
    public function retrieve(string $agentId, array $parameters = []): AgentResponse
    {
        $payload = Payload::retrieve('agents', $agentId, parameters: $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentResponse::from($response->data(), $response->meta());
    }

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
    public function update(string $agentId, array $parameters): AgentResponse
    {
        $payload = Payload::modify('agents', $agentId, self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives an agent, which can't be undone: no new session can use it, and those running go on. An agent can't be
     * deleted.
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/archive
     */
    public function archive(string $agentId): AgentResponse
    {
        $payload = Payload::create(ResourceUri::path('agents', $agentId, 'archive'), [])->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists an agent's versions.
     */
    public function versions(): AgentVersions
    {
        return new AgentVersions($this->transporter);
    }
}
