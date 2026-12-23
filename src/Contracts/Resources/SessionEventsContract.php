<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Generator;

interface SessionEventsContract
{
    /**
     * Lists a session's history, the oldest event first, a page at a time (`page` takes the last page's `nextPage`, and
     * `limit` goes up to 1,000): of some `types` only, by `created_at` (`['gte' => ..., 'lt' => ...]`), or the newest
     * first with `order` `desc`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $sessionId, array $parameters = []): SessionEventListResponse;

    /**
     * Lists a session's whole history, page by page: the client follows the cursor until the last page and yields one
     * `SessionEvent` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionEvent, mixed, void>
     */
    public function iterate(string $sessionId, array $parameters = []): Generator;

    /**
     * Sends a session its next `events`: a `user.message`, a `user.interrupt`, the answer to a tool call
     * (`user.custom_tool_result`, `user.tool_confirmation`), a `user.define_outcome` or a `system.message`. It returns as
     * soon as they're queued: a null `processedAt` is an event the agent hasn't taken yet.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/send
     *
     * @param  array<string, mixed>  $parameters
     */
    public function send(string $sessionId, array $parameters): SentSessionEventsResponse;

    /**
     * Streams a session's events from now on: open it before you send what they answer. `event_deltas` (`agent.message`,
     * `agent.thinking`) adds previews of what the agent is still writing, which `SessionPreviews` puts together.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/stream
     *
     * @param  array<string, mixed>  $parameters
     */
    public function stream(string $sessionId, array $parameters = []): SessionEventStream;
}
