<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\SessionEventsContract;
use Anthropic\Resources\Concerns\FollowsSessions;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\RunsSessionTools;
use Anthropic\Resources\SessionEvents;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Closure;
use Generator;
use RuntimeException;

class SessionEventsTestResource implements SessionEventsContract
{
    use FollowsSessions {
        follow as private reconnect;
    }
    use Paginates;
    use RunsSessionTools;
    use Testable;

    protected function resource(): string
    {
        return SessionEvents::class;
    }

    public function list(string $sessionId, array $parameters = []): SessionEventListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function send(string $sessionId, array $parameters): SentSessionEventsResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function stream(string $sessionId, array $parameters = []): SessionEventStream
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Follows a session as the client does, without its pauses: each connection takes a stream (`stream`), the session
     * (`Sessions::class`'s `retrieve`) and its history (`list`) from the fake, in that order, and the first one then the
     * answer to what it sends (`send`). It gives up after 100 connections, where the client would go on.
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<array<string, mixed>>  $send
     * @param  (Closure(int): void)|null  $sleep
     * @return Generator<int, SessionEvent, mixed, void>
     */
    public function follow(string $sessionId, array $parameters = [], array $send = [], ?Closure $sleep = null): Generator
    {
        $pauses = 0;

        return $this->reconnect($sessionId, $parameters, $send, $sleep ?? static function (int $seconds) use (&$pauses): void {
            if (++$pauses === 100) {
                throw new RuntimeException('follow() connected 100 times, and the session never ended. A stream can be read once: give respondTo() a closure that makes a new one each time, or leave the loop at the event you wait for.');
            }
        });
    }

    private function sendOnce(string $sessionId, array $parameters): SentSessionEventsResponse
    {
        return $this->send($sessionId, $parameters);
    }

    private function session(string $sessionId): SessionResponse
    {
        return $this->sessions()->retrieve($sessionId);
    }

    private function sessions(): SessionsTestResource
    {
        return new SessionsTestResource($this->fake);
    }

    /**
     * A tool runner of the fake doesn't sleep, and gives up after 1,000 pauses, more than an hour of them, where the client's
     * would go on.
     */
    private function pausing(?Closure $sleep): Closure
    {
        $pauses = 0;

        return $sleep ?? static function (int $seconds) use (&$pauses): void {
            if (++$pauses === 1000) {
                throw new RuntimeException('The tool runner looked at the session 1,000 times, and it never ended: give the fake a session whose status is idle, or the runner a timeout.');
            }
        };
    }
}
