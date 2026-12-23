<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Concerns\Sessions;

use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Testing\Responses\Concerns\FakesStreamBodies;
use Anthropic\Testing\Responses\Fixtures\Sessions\SessionEventListResponseFixture;

trait FakeableForSessionEventStream
{
    use FakesStreamBodies;

    /**
     * A stream of the reference's example events, of the events given (arrays with their `type`, or `SessionEvent`s), or
     * of a stream resource, as the API sends them. A list that doesn't end the session gets a `session.status_terminated`
     * after its last event, since `follow()` would otherwise open the next stream; a resource is sent as it is.
     * `$headers` go on the response, which `meta()` reads; the other fakes' rate-limit headers and request ID without
     * them.
     *
     * @param  resource|list<array<string, mixed>|SessionEvent>|null  $source
     * @param  array<string, string|list<string>>|null  $headers
     */
    public static function fake($source = null, ?array $headers = null): SessionEventStream
    {
        $source ??= SessionEventListResponseFixture::ATTRIBUTES['data'];

        if (is_array($source)) {
            $events = array_map(fn (array|SessionEvent $event): array => $event instanceof SessionEvent ? $event->toArray() : $event, array_values($source));

            if (array_intersect(array_column($events, 'type'), ['session.status_terminated', 'session.deleted']) === []) {
                $events[] = ['id' => 'sevt_fake_terminated', 'processed_at' => '2026-03-15T10:00:00Z', 'type' => 'session.status_terminated'];
            }

            $source = implode('', array_map(
                fn (array $event): string => "event: message\ndata: ".json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n",
                $events,
            ));
        }

        return new SessionEventStream(self::fakeHttpResponse($source, $headers ?? self::fakeMetaHeaders()));
    }
}
