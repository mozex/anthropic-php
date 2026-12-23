<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\SessionEventsContract;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Closure;
use Generator;

/**
 * @phpstan-import-type SessionEventListShape from SessionEventListResponse
 * @phpstan-import-type SentSessionEventsShape from SentSessionEventsResponse
 */
class SessionEvents implements SessionEventsContract
{
    use Concerns\FollowsSessions;
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\RunsSessionTools;
    use Concerns\Transportable;

    /**
     * Lists a session's history, the oldest event first, a page at a time (`page` takes the last page's `nextPage`, and
     * `limit` goes up to 1,000): of some `types` only, by `created_at` (`['gte' => ..., 'lt' => ...]`), or the newest
     * first with `order` `desc`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $sessionId, array $parameters = []): SessionEventListResponse
    {
        $payload = Payload::list(ResourceUri::path('sessions', $sessionId, 'events'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionEventListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionEventListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists a session's whole history, page by page: the client follows the cursor until the last page and yields one
     * `SessionEvent` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionEvent, mixed, void>
     */
    public function iterate(string $sessionId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): SessionEventListResponse => $this->list($sessionId, $parameters), fn (SessionEventListResponse $page): array => $page->data);
    }

    /**
     * Sends a session its next `events`: a `user.message`, a `user.interrupt`, the answer to a tool call
     * (`user.custom_tool_result`, `user.tool_confirmation`), a `user.define_outcome` or a `system.message`. It returns as
     * soon as they're queued: a null `processedAt` is an event the agent hasn't taken yet.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/send
     *
     * @param  array<string, mixed>  $parameters
     */
    public function send(string $sessionId, array $parameters): SentSessionEventsResponse
    {
        $payload = Payload::create(ResourceUri::path('sessions', $sessionId, 'events'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SentSessionEventsShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SentSessionEventsResponse::from($response->data(), $response->meta());
    }

    /**
     * Streams a session's events from now on: open it before you send what they answer, or let `follow()` do both, which
     * reads the history too and outlives the connection. `event_deltas` (`agent.message`, `agent.thinking`) adds previews of what the agent is still writing,
     * which `SessionPreviews` puts together.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/events/stream
     *
     * @param  array<string, mixed>  $parameters
     */
    public function stream(string $sessionId, array $parameters = []): SessionEventStream
    {
        $payload = Payload::list(ResourceUri::path('sessions', $sessionId, 'events', 'stream'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        return new SessionEventStream($this->transporter->requestStream($payload));
    }

    private function sendOnce(string $sessionId, array $parameters): SentSessionEventsResponse
    {
        return (new self($this->transporter->withOptions(['max_retries' => 0])))->send($sessionId, $parameters);
    }

    private function session(string $sessionId): SessionResponse
    {
        return $this->sessions()->retrieve($sessionId);
    }

    private function sessions(): Sessions
    {
        return new Sessions($this->transporter);
    }

    private function pausing(?Closure $sleep): ?Closure
    {
        return $sleep;
    }
}
