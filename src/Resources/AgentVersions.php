<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\AgentVersionsContract;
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
class AgentVersions implements AgentVersionsContract
{
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists an agent's versions, each the agent as that version has it, a page at a time (`page` takes the last page's
     * `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/agents/versions/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $agentId, array $parameters = []): AgentListResponse
    {
        $payload = Payload::list(ResourceUri::path('agents', $agentId, 'versions'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<AgentListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return AgentListResponse::from($response->data(), $response->meta());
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
