<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Closure;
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
     * Streams a session's events from now on: open it before you send what they answer, or let `follow()` do both, which
     * reads the history too and outlives the connection. `event_deltas` (`agent.message`, `agent.thinking`) adds previews
     * of what the agent is still writing, which `SessionPreviews` puts together.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/stream
     *
     * @param  array<string, mixed>  $parameters
     */
    public function stream(string $sessionId, array $parameters = []): SessionEventStream;

    /**
     * Follows a session across dropped connections: yields its whole history, then each event as it happens, every one
     * once. Nothing is requested, or sent, until you loop over it. When the stream ends, fails or goes silent for twice
     * the HTTP client's timeout, it opens another and reads the history again for what came meanwhile, after a pause that
     * grows to 10 seconds and starts over with the next event, or the longer one a `retry-after` asks for. A message you
     * sent comes twice when it had to wait: listed first, with a null `processedAt`, and again once the agent took it.
     *
     * It ends when the session does, terminated, archived or deleted, and not when it goes idle: leave the loop at the
     * `session.status_idle` you wait for. What the API refuses (a 401, a 404 for a session that isn't there, the
     * monthly spend limit) is thrown.
     *
     * `$send` are events for the session, sent once, as soon as the stream is open: the loop then starts with them, and
     * leaves out the history before. The API previews nothing of an answer already under way when a stream opens, so
     * this is how to see the answer to a message from its first word. When sending them fails, that's thrown and never
     * tried again, whatever the client's retries are, since they may have arrived; only a rate limit's 429, which
     * says they didn't, is waited out.
     *
     * `$parameters` are `stream()`'s. With `event_deltas`, pass each event to a `SessionPreviews`.
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<array<string, mixed>>  $send
     * @param  (Closure(int): void)|null  $sleep  sleeps the given seconds between connections; `sleep()` without it
     * @return Generator<int, SessionEvent, mixed, void>
     *
     * @throws ErrorException when the API refuses to give the session, or didn't take what was sent
     */
    public function follow(string $sessionId, array $parameters = [], array $send = [], ?Closure $sleep = null): Generator;
}
