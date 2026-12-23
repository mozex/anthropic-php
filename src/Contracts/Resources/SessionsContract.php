<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Generator;

interface SessionsContract
{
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
    public function list(array $parameters = []): SessionListResponse;

    /**
     * Lists every session, page by page: the client follows the cursor until the last page and yields one
     * `SessionResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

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
    public function create(array $parameters): SessionResponse;

    /**
     * Retrieves a session, with its `status` and what it has used so far.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/retrieve
     */
    public function retrieve(string $sessionId): SessionResponse;

    /**
     * Updates a session: `title`, `metadata` (merged, a `null` value removing its key), `budget` (a higher one, or
     * `null` to remove it, lets a session that reached its budget go on) and, while it's idle, `agent` with its `tools`
     * or `mcp_servers`, each list replacing the session's own whole.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $sessionId, array $parameters): SessionResponse;

    /**
     * Archives a session: it takes no more events, and its history stays. A running one has to be interrupted first.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/archive
     */
    public function archive(string $sessionId): SessionResponse;

    /**
     * Deletes a session for good, with its events, its sandbox and the files it wrote. A running one has to be
     * interrupted first.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/delete
     */
    public function delete(string $sessionId): DeletedSessionResponse;

    /**
     * Lists, adds, retrieves, updates and deletes what a session has mounted.
     */
    public function resources(): SessionResourcesContract;

    /**
     * Sends a session its events, lists its history, and streams or follows what happens in it.
     */
    public function events(): SessionEventsContract;
}
