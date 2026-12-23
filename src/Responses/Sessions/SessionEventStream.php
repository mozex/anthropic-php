<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Contracts\ResponseStreamContract;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Responses\Concerns\ReadsStreams;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Testing\Responses\Concerns\Sessions\FakeableForSessionEventStream;
use Generator;
use JsonException;
use Psr\Http\Message\ResponseInterface;

/**
 * A session's events as they happen, from when the stream was opened. It stays open while the session is idle, and ends
 * when the server or the network ends the connection, which says nothing about the session: `follow()` opens another and
 * fills the gap.
 *
 * @phpstan-import-type SessionEventShape from SessionEvent
 *
 * @implements ResponseStreamContract<SessionEvent>
 */
class SessionEventStream implements ResponseHasMetaInformationContract, ResponseStreamContract
{
    use FakeableForSessionEventStream;
    use ReadsStreams;

    private bool $closed = false;

    /**
     * Creates a new Session Event Stream instance.
     */
    public function __construct(
        private readonly ResponseInterface $response,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @return Generator<int, SessionEvent>
     *
     * @throws ErrorException on an `error` frame, which ends the stream (a `session.error` is an event like any other)
     */
    public function getIterator(): Generator
    {
        if ($this->isClosed()) {
            return;
        }

        $body = $this->response->getBody();

        foreach ($this->readEvents($body) as $data) {
            try {
                $event = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                // a connection that dropped partway through an event
                if ($this->cutOff || $body->eof()) {
                    return;
                }

                throw $exception;
            }

            if (! is_array($event)) {
                continue;
            }

            // by the data's type: every event goes under one SSE name
            $type = $event['type'] ?? null;

            if ($type === 'error' || ($type === null && isset($event['error']))) {
                throw $this->error($event);
            }

            if (! is_string($type) || $type === 'ping') {
                continue;
            }

            /** @var array{SessionEventShape} $events */
            $events = EmptyObjects::inputs([$event], "[{$data}]");

            yield SessionEvent::from($events[0]);

            // the loop over the events can close it
            if ($this->isClosed()) {
                return;
            }
        }
    }

    /**
     * Ends the stream here, for one you won't read on: its connection closes, and reading it again gives nothing. A
     * stream you drop closes by itself.
     */
    public function close(): void
    {
        if (! $this->closed) {
            $this->closed = true;
            $this->response->getBody()->close();
        }
    }

    public function meta(): MetaInformation
    {
        return MetaInformation::from($this->response->getHeaders());
    }

    /**
     * Read through here, since a `yield` lets the caller close the stream between two lines of its loop.
     *
     * @phpstan-impure
     */
    private function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @param  array<array-key, mixed>  $event
     */
    private function error(array $event): ErrorException
    {
        $error = $event['error'] ?? null;

        /** @var array{type?: ?string, message?: string|array<int, string>, details?: mixed, request_id?: ?string} $contents */
        $contents = is_array($error) ? $error : ['message' => is_string($error) ? $error : 'The session\'s stream failed.'];

        if (is_string($event['request_id'] ?? null)) {
            $contents['request_id'] = $event['request_id'];
        }

        return ErrorException::forType($contents, $this->response);
    }
}
