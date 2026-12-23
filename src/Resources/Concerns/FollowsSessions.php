<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\RetryableException;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionResponse;
use Closure;
use Generator;
use JsonException;
use RuntimeException;

trait FollowsSessions
{
    /**
     * The most seconds between two connections.
     */
    private const LONGEST_PAUSE = 10;

    /**
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionEvent, mixed, void>
     */
    abstract public function iterate(string $sessionId, array $parameters = []): Generator;

    /**
     * @param  array<string, mixed>  $parameters
     */
    abstract public function stream(string $sessionId, array $parameters = []): SessionEventStream;

    /**
     * @param  array<string, mixed>  $parameters
     */
    abstract public function send(string $sessionId, array $parameters): SentSessionEventsResponse;

    /**
     * The session itself, whose status can say it's over before its events do.
     */
    abstract private function session(string $sessionId): SessionResponse;

    /**
     * Follows a session across dropped connections: yields its whole history, then each event as it happens, every one
     * once. When the stream ends, fails or goes silent for twice the HTTP client's timeout, it opens another and reads
     * the history again for what came meanwhile, after a pause that grows to 10 seconds and starts over with the next
     * event. A message you sent comes twice when it had to wait: listed first, with a null `processedAt`, and again once
     * the agent took it.
     *
     * It ends when the session does, terminated, archived or deleted, and not when it goes idle: leave the loop at the
     * `session.status_idle` you wait for. What the API refuses (a 401, a 404 for a session that isn't there) is thrown.
     *
     * `$send` are events for the session, sent once, as soon as the stream is open: the loop then starts with them, and
     * leaves out the history before. The API previews nothing of an answer already under way when a stream opens, so
     * this is how to see the answer to a message from its first word. When sending them fails, that's thrown, whatever
     * it was: they may have arrived.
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
    public function follow(string $sessionId, array $parameters = [], array $send = [], ?Closure $sleep = null): Generator
    {
        $sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
        $seen = [];
        $sending = false;
        $pause = 1;

        while (true) {
            $connection = $this->connection($sessionId, $parameters, $send, $sending, $seen);

            try {
                foreach ($connection as $event) {
                    $pause = 1;

                    // one at a time, so the keys run on across connections
                    yield $event;
                }

                if ($connection->getReturn()) {
                    return;
                }
            } catch (ConnectionException|RetryableException $exception) {
                // the request or the stream got no answer
                if ($sending) {
                    throw $exception;
                }
            } catch (ErrorException $exception) {
                if ($sending) {
                    throw $exception;
                }

                // deleted between two connections, where nothing could say so
                if ($exception->getStatusCode() === 404 && $seen !== []) {
                    return;
                }

                if (self::isRefused($exception)) {
                    throw $exception;
                }
            }

            $sleep($pause);
            $pause = min($pause * 2, self::LONGEST_PAUSE);
        }
    }

    /**
     * What one connection has to say that wasn't said before. The stream opens first, so nothing falls between it and the
     * history, and what comes on both is skipped on the stream.
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<array<string, mixed>>  $send  what's still to be sent, emptied once it was
     * @param  bool  $sending  whether it failed while it was
     * @param  array<string, bool>  $seen  the events given so far, by ID, and whether the session had processed each
     * @return Generator<int, SessionEvent, mixed, bool> whether the session is over
     */
    private function connection(string $sessionId, array $parameters, array &$send, bool &$sending, array &$seen): Generator
    {
        $betas = array_intersect_key($parameters, ['betas' => true]);
        $stream = $this->stream($sessionId, $parameters);

        try {
            $over = $this->session($sessionId)->status === 'terminated';
            $answered = [];

            foreach ($this->iterate($sessionId, ['limit' => 1000, ...$betas]) as $event) {
                $over = $over || self::isLast($event);

                if ($event->type === 'span.model_request_end' && $event->modelRequestStartId !== null) {
                    $answered[$event->modelRequestStartId] = true;
                }

                if (self::isNew($event, $seen) && $send === []) {
                    yield $event;
                }
            }

            if ($send !== []) {
                $sending = true;
                $sent = $this->send($sessionId, ['events' => $send, ...$betas]);
                [$send, $sending] = [[], false];

                foreach ($sent->data as $event) {
                    if (self::isNew($event, $seen)) {
                        yield $event;
                    }
                }
            }

            if ($over) {
                return true;
            }

            $isAnswered = false;

            try {
                foreach ($stream as $event) {
                    if ($event->type === 'span.model_request_start') {
                        $isAnswered = $event->id !== null && isset($answered[$event->id]);
                    }

                    if (in_array($event->type, ['event_start', 'event_delta'], true)) {
                        // a preview the history went past, whose end was given already, would never close
                        if (! $isAnswered && $event->eventId !== null && ! isset($seen[$event->eventId])) {
                            yield $event;
                        }

                        continue;
                    }

                    if (self::isNew($event, $seen)) {
                        yield $event;
                    }

                    if (self::isLast($event)) {
                        return true;
                    }
                }
            } catch (RuntimeException|JsonException) {
                // the body broke off, or an event in it did: the history has what's missing
            }

            return false;
        } finally {
            $stream->close();
        }
    }

    /**
     * Whether an event wasn't given yet, or was while it still waited for the agent and now is processed.
     *
     * @param  array<string, bool>  $seen
     */
    private static function isNew(SessionEvent $event, array &$seen): bool
    {
        $processed = $event->processedAt !== null;

        if ($event->id === null) {
            return true;
        }

        if (isset($seen[$event->id]) && ($seen[$event->id] || ! $processed)) {
            return false;
        }

        $seen[$event->id] = $processed;

        return true;
    }

    /**
     * Whether no event can follow this one.
     */
    private static function isLast(SessionEvent $event): bool
    {
        return in_array($event->type, ['session.status_terminated', 'session.deleted'], true);
    }

    /**
     * Whether the API answered and won't change its mind; an `error` event in a stream, whose status is 200, is no answer.
     */
    private static function isRefused(ErrorException $exception): bool
    {
        $status = $exception->getStatusCode();

        return $status >= 300 && $status < 500 && ! in_array($status, [408, 409, 429], true);
    }
}
