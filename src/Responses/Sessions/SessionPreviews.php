<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * What the agent's messages say so far, while it still writes them. Open the stream with `['event_deltas' =>
 * ['agent.message']]` and pass every event to `add()`: a preview grows with each `event_delta`, and goes when its whole
 * `agent.message` arrives, or at the `span.model_request_end` of a request that failed or was interrupted.
 *
 * A preview is the start of the text and can stop short of it, since the API can stop sending deltas under load: show
 * it, and keep the message.
 */
class SessionPreviews
{
    /**
     * The text blocks of each message still being written, by its event ID and the block's index.
     *
     * @var array<string, array<int, string>>
     */
    private array $open = [];

    /**
     * Takes the next event of the stream; one that isn't about a preview changes nothing.
     *
     * @return $this
     */
    public function add(SessionEvent $event): static
    {
        $id = $event->eventId;

        if ($event->type === 'event_start' && $id !== null && ($event->event['type'] ?? null) === 'agent.message') {
            $this->open[$id] ??= [];
        }

        // one without its start is late, or of a message that already came
        if ($event->type === 'event_delta' && $id !== null && isset($this->open[$id])) {
            $index = is_int($event->delta['index'] ?? null) ? $event->delta['index'] : 0;
            $this->open[$id][$index] = ($this->open[$id][$index] ?? '').$event->text();
        }

        if ($event->type === 'agent.message' && $event->id !== null) {
            unset($this->open[$event->id]);
        }

        // every message of the request that comes has come by now
        if ($event->type === 'span.model_request_end') {
            $this->open = [];
        }

        return $this;
    }

    /**
     * The text so far of the message with this event ID; null when it isn't being written.
     */
    public function text(string $eventId): ?string
    {
        return isset($this->open[$eventId]) ? implode('', $this->open[$eventId]) : null;
    }

    /**
     * The text so far of every message being written, by its event ID.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        return array_map(fn (array $blocks): string => implode('', $blocks), $this->open);
    }
}
