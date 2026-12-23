<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;
use SensitiveParameter;

/**
 * @phpstan-import-type SessionShape from SessionResponse
 * @phpstan-import-type SessionListShape from SessionListResponse
 */
class Sessions implements SessionsContract
{
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists the sessions, the newest first, a page at a time (`page` takes a page's `nextPage`, or its `prevPage` to go
     * back): by `agent_id` and `agent_version`, `statuses`, `created_at` (`['gte' => ..., 'lt' => ...]`),
     * `deployment_id` or `memory_store_id`, archived ones only with `include_archived`, the oldest first with
     * `order` `asc`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): SessionListResponse
    {
        $payload = Payload::list('sessions', $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every session, page by page: the client follows the cursor until the last page and yields one
     * `SessionResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (SessionListResponse $page): array => $page->data);
    }

    /**
     * Starts a session: `agent` (an ID for its latest version, `['type' => 'agent', 'id' => ..., 'version' => 1]`, or
     * one with `agent_with_overrides`), `environment_id`, and optionally `initial_events` (its first messages, so it
     * starts at once), `title`, `resources` (files, repositories and memory stores to mount), `vault_ids`, `budget`,
     * `async_tools` and `metadata`. A budget and async tools can only be set here.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(#[SensitiveParameter] array $parameters): SessionResponse
    {
        $payload = Payload::create('sessions', self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a session, with its `status` and what it has used so far.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/retrieve
     */
    public function retrieve(string $sessionId): SessionResponse
    {
        $payload = Payload::retrieve('sessions', $sessionId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a session: `title`, `metadata` (merged, a `null` value removing its key), `budget` (a higher one, or
     * `null` to remove it, lets a session that reached its budget go on) and, while it's idle, `agent` with its `tools`
     * or `mcp_servers`, each list replacing the session's own whole.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $sessionId, array $parameters): SessionResponse
    {
        $payload = Payload::modify('sessions', $sessionId, self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives a session: it takes no more events, and its history stays. A running one has to be interrupted first.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/archive
     */
    public function archive(string $sessionId): SessionResponse
    {
        $payload = Payload::create(ResourceUri::path('sessions', $sessionId, 'archive'), [])->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes a session for good, with its events, its sandbox and the files it wrote. A running one has to be
     * interrupted first.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/delete
     */
    public function delete(string $sessionId): DeletedSessionResponse
    {
        $payload = Payload::delete('sessions', $sessionId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<array{id: string, type: string, session_id?: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedSessionResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists, adds, retrieves, updates and deletes what a session has mounted.
     */
    public function resources(): SessionResources
    {
        return new SessionResources($this->transporter);
    }

    /**
     * Sends a session its events, lists its history, and streams or follows what happens in it.
     */
    public function events(): SessionEvents
    {
        return new SessionEvents($this->transporter);
    }
}
