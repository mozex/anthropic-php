<?php

declare(strict_types=1);

use Anthropic\Exceptions\AuthenticationException;
use Anthropic\Exceptions\BadRequestException;
use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InternalServerException;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Resources\SessionEvents;
use Anthropic\Resources\Sessions;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionPreviews;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Tool;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

/**
 * @param  list<SessionEvent>|SessionEventStream  $events
 * @return list<string|null>
 */
function sessionEventIds(iterable $events): array
{
    return array_map(fn (SessionEvent $event): ?string => $event->id, [...$events]);
}

function apiError(int $status, string $type, ?string $code = null): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => 'No.', ...($code === null ? [] : ['details' => ['error_code' => $code]])], 'request_id' => 'req_1']));
}

test('events are sent with the reference\'s request, under the beta', function () {
    $history = [];
    $client = historyClient($history, '{"data":['.sessionEventDocsExamples()['user.message'].']}');

    $sent = $client->sessions()->events()->send('sesn_011CZkZAtmR3yMPDzynEDxu7', ['events' => [['content' => [['text' => 'Where is my order #1234?', 'type' => 'text']], 'type' => 'user.message']]]);

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/sessions/sesn_011CZkZAtmR3yMPDzynEDxu7/events')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01')
        ->and((string) sentRequest($history)->getBody())->toBe('{"events":[{"content":[{"text":"Where is my order #1234?","type":"text"}],"type":"user.message"}]}')
        ->and($sent)->toBeInstanceOf(SentSessionEventsResponse::class)
        ->and($sent->data[0])->toBeInstanceOf(SessionEvent::class)
        ->id->toBe('sevt_011CZkZGPp1iBcp4kaQSihUm')
        ->and($sent->toArray())->toBe(['data' => [json_decode(sessionEventDocsExamples()['user.message'], true)]]);
});

test('the history is listed by its filters and walked page by page', function () {
    $history = [];
    $page = json_decode('{"data":['.sessionEventDocsExamples()['user.message'].','.sessionEventDocsExamples()['agent.message'].'],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}', true);
    $client = historyClient($history, (string) json_encode($page), (string) json_encode($page), '{"data":['.sessionEventDocsExamples()['agent.tool_use'].']}');
    $events = $client->sessions()->events();

    $first = $events->list('sesn_1', ['types' => ['agent.message', 'user.message'], 'created_at' => ['gte' => new DateTimeImmutable('2026-03-15T10:00:00Z')], 'order' => 'desc', 'limit' => 2]);
    $walked = iterator_to_array($events->iterate('sesn_1', ['limit' => 2]));

    expect(urldecode((string) sentRequest($history)->getUri()))->toEndWith('/v1/sessions/sesn_1/events?types[]=agent.message&types[]=user.message&created_at[gte]=2026-03-15T10:00:00+00:00&order=desc&limit=2')
        ->and($first)->toBeInstanceOf(SessionEventListResponse::class)
        ->nextPage->toBe('page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->toArray()->toBe($page)
        ->and(sessionEventIds($walked))->toBe(['sevt_011CZkZGPp1iBcp4kaQSihUm', 'sevt_011CZkZHPq1jCdq5mbRTjiVn', 'sevt_01def'])
        ->and(urldecode(sentRequest($history, 2)->getUri()->getQuery()))->toBe('limit=2&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->and(sentRequest($history, 2)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
});

test('a stream is asked for with its previews, and gives each event but the pings', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream([
        sessionEvent('session.status_running', 'sevt_1'),
        ['type' => 'ping'],
        "data: {\"no\":\"type\"}\n\n",
        "data: [1]\n\n",
        // an event like any other, though it has an `error`
        sessionEvent('session.error', 'sevt_2', ['error' => ['type' => 'unknown_error', 'message' => 'Oops', 'retry_status' => ['type' => 'retrying']]]),
        sessionEvent('session.status_idle', 'sevt_3', ['stop_reason' => ['type' => 'end_turn']]),
    ])->withHeader('request-id', 'req_1'));

    $stream = $client->sessions()->events()->stream('sesn_1', ['event_deltas' => ['agent.message', 'agent.thinking']]);

    expect($stream)->toBeInstanceOf(SessionEventStream::class)
        ->and($stream->meta()->requestId)->toBe('req_1')
        ->and(sessionEventIds($stream))->toBe(['sevt_1', 'sevt_2', 'sevt_3'])
        ->and(sentRequest($history)->getMethod())->toBe('GET')
        ->and(urldecode((string) sentRequest($history)->getUri()))->toEndWith('/v1/sessions/sesn_1/events/stream?event_deltas[]=agent.message&event_deltas[]=agent.thinking')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
});

test('an error frame ends a stream with its exception', function (string $frame, string $class, string $message, ?string $requestId) {
    $history = [];
    $client = scriptedClient($history, sessionStream([sessionEvent('session.status_running', 'sevt_1'), $frame]));
    $given = [];

    try {
        foreach ($client->sessions()->events()->stream('sesn_1') as $event) {
            $given[] = $event->id;
        }
    } catch (ErrorException $exception) {
        expect($exception)->toBeInstanceOf($class)
            ->and($exception->getMessage())->toBe($message)
            ->and($exception->getRequestId())->toBe($requestId)
            ->and($given)->toBe(['sevt_1']);

        return;
    }

    $this->fail('nothing was thrown');
})->with([
    'the API\'s' => ["event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"},\"request_id\":\"req_2\"}\n\n", OverloadedException::class, 'Overloaded', 'req_2'],
    'one without a type' => ["data: {\"error\":\"broken\"}\n\n", ErrorException::class, 'broken', null],
    'one without an error' => ["data: {\"type\":\"error\"}\n\n", ErrorException::class, 'The session\'s stream failed.', null],
]);

test('a stream whose connection drops partway through an event ends before it, and a broken event throws', function () {
    $history = [];
    $client = scriptedClient(
        $history,
        sessionStream([sessionEvent('session.status_running', 'sevt_1'), "event: message\ndata: {\"id\":\"sevt_2\",\"ty"]),
        sessionStream(["data: {broken\n\n".str_repeat(": padding\n", 7000), sessionEvent('session.status_running', 'sevt_1')]),
    );

    expect(sessionEventIds($client->sessions()->events()->stream('sesn_1')))->toBe(['sevt_1'])
        ->and(fn () => sessionEventIds($client->sessions()->events()->stream('sesn_1')))->toThrow(JsonException::class);
});

test('a closed stream gives nothing more', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream([sessionEvent('session.status_running', 'sevt_1'), sessionEvent('session.status_idle', 'sevt_2')]));
    $stream = $client->sessions()->events()->stream('sesn_1');
    $given = [];

    foreach ($stream as $event) {
        $given[] = $event->id;
        $stream->close();
    }

    $stream->close();

    expect($given)->toBe(['sevt_1'])
        ->and(sessionEventIds($stream))->toBe([]);
});

test('follow() opens the stream, reads the session and its history, and gives each event once', function () {
    $history = [];
    $client = scriptedClient(
        $history,
        // open while the history is read, so it has two of its events too
        sessionStream([sessionEvent('user.message', 'sevt_2'), sessionEvent('agent.message', 'sevt_3'), sessionEvent('session.status_idle', 'sevt_4')]),
        sessionStatus('running'),
        sessionHistory([sessionEvent('session.status_running', 'sevt_1'), sessionEvent('user.message', 'sevt_2')], 'page_2'),
        sessionHistory([sessionEvent('agent.message', 'sevt_3')]),
        // the connection dropped, and an event went missing with it
        sessionStream([sessionEvent('session.status_running', 'sevt_6'), sessionEvent('session.status_terminated', 'sevt_7'), sessionEvent('user.message', 'sevt_8')]),
        sessionStatus('running'),
        sessionHistory([sessionEvent('session.status_running', 'sevt_1'), sessionEvent('user.message', 'sevt_2'), sessionEvent('agent.message', 'sevt_3'), sessionEvent('session.status_idle', 'sevt_4'), sessionEvent('user.message', 'sevt_5')]),
    );

    expect(followed($client, ['event_deltas' => ['agent.message'], 'betas' => ['extra-2026-01-01']]))->toBe([['sevt_1', 'sevt_2', 'sevt_3', 'sevt_4', 'sevt_5', 'sevt_6', 'sevt_7'], [1]])
        ->and(array_map(fn (array $entry): string => urldecode((string) $entry['request']->getUri()), $history))->toBe([
            'https://api.anthropic.com/v1/sessions/sesn_1/events/stream?event_deltas[]=agent.message',
            'https://api.anthropic.com/v1/sessions/sesn_1',
            'https://api.anthropic.com/v1/sessions/sesn_1/events?limit=1000',
            'https://api.anthropic.com/v1/sessions/sesn_1/events?limit=1000&page=page_2',
            'https://api.anthropic.com/v1/sessions/sesn_1/events/stream?event_deltas[]=agent.message',
            'https://api.anthropic.com/v1/sessions/sesn_1',
            'https://api.anthropic.com/v1/sessions/sesn_1/events?limit=1000',
        ])
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('extra-2026-01-01,managed-agents-2026-04-01')
        ->and(sentRequest($history, 2)->getHeaderLine('anthropic-beta'))->toBe('extra-2026-01-01,managed-agents-2026-04-01');
});

test('follow() numbers its events on across connections', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream([]), sessionStatus('running'), sessionHistory([sessionEvent('user.message', 'sevt_1')]), sessionStream([sessionEvent('session.deleted', 'sevt_2')]), sessionStatus('idle'), sessionHistory([]));

    expect(array_keys(iterator_to_array($client->sessions()->events()->follow('sesn_1', sleep: fn () => null))))->toBe([0, 1]);
});

test('follow() goes on after whatever drops a connection', function (Closure $drop) {
    $history = [];
    $terminated = [sessionStream([sessionEvent('session.status_terminated', 'sevt_9')]), sessionStatus('running'), sessionHistory([sessionEvent('user.message', 'sevt_1'), sessionEvent('agent.message', 'sevt_2')])];
    $client = scriptedClient($history, ...$drop(), ...$terminated);

    expect(followed($client))->toBe([['sevt_1', 'sevt_2', 'sevt_9'], [1]]);
})->with([
    'partway through an event' => [fn (): array => [sessionStream([sessionEvent('user.message', 'sevt_1'), 'data: {"id":"sevt_2"']), sessionStatus('running'), sessionHistory([])]],
    'a broken event' => [fn (): array => [sessionStream([sessionEvent('user.message', 'sevt_1'), "data: {broken\n\n".str_repeat(": padding\n", 7000)]), sessionStatus('running'), sessionHistory([])]],
    'a body that broke' => [fn (): array => [sessionStream(stallingBody([sessionFrames([sessionEvent('user.message', 'sevt_1')]), null], timesOut: false)), sessionStatus('running'), sessionHistory([])]],
    'a silence' => [fn (): array => [sessionStream(stallingBody([sessionFrames([sessionEvent('user.message', 'sevt_1')]), null, null], timesOut: true)), sessionStatus('running'), sessionHistory([])]],
    'an error frame' => [fn (): array => [sessionStream([sessionEvent('user.message', 'sevt_1'), ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'Gone']]]), sessionStatus('running'), sessionHistory([])]],
    'a stream refused for now' => [fn (): array => [apiError(429, 'rate_limit_error')]],
    'a stream that failed' => [fn (): array => [apiError(529, 'overloaded_error')]],
    'no answer to the stream' => [fn (): array => [guzzleUnanswered('Connection refused', new Request('GET', 'https://api.anthropic.com'))]],
    'a session that failed' => [fn (): array => [sessionStream([]), apiError(500, 'api_error')]],
    'a history cut off partway' => [fn (): array => [sessionStream([]), sessionStatus('running'), guzzleCutOff('transfer closed with outstanding read data remaining', new Request('GET', 'https://api.anthropic.com'), new Response(200))]],
    'a session cut off partway' => [fn (): array => [sessionStream([]), guzzleCutOff('transfer closed with outstanding read data remaining', new Request('GET', 'https://api.anthropic.com'), new Response(200))]],
    'no answer to a token exchange' => [fn (): array => [new OAuthException(0, 'No answer.')]],
    'a token endpoint that failed' => [fn (): array => [new OAuthException(503, 'Unavailable.')]],
    'a history that failed' => [fn (): array => [sessionStream([]), sessionStatus('running'), apiError(503, 'api_error')]],
]);

test('follow() pauses for longer each time nothing comes, and starts over once something does', function () {
    $history = [];
    $nothing = fn (): array => [sessionStream([]), sessionStatus('running'), sessionHistory([])];
    $client = scriptedClient(
        $history,
        ...$nothing(), ...$nothing(), ...$nothing(), ...$nothing(), ...$nothing(), ...$nothing(),
        ...[sessionStream([sessionEvent('user.message', 'sevt_1')]), sessionStatus('running'), sessionHistory([])],
        ...$nothing(),
        ...[sessionStream([sessionEvent('session.status_terminated', 'sevt_2')]), sessionStatus('running'), sessionHistory([])],
    );

    expect(followed($client))->toBe([['sevt_1', 'sevt_2'], [1, 2, 4, 8, 10, 10, 1, 2]]);
});

test('follow() waits for as long as the API asks', function () {
    $history = [];
    $client = scriptedClient($history, apiError(429, 'rate_limit_error')->withHeader('retry-after', '60'), apiError(429, 'rate_limit_error')->withHeader('retry-after', '1'), sessionStream([]), sessionStatus('terminated'), sessionHistory([]));

    expect(followed($client))->toBe([[], [60, 2]]);
});

test('follow() throws what the API refuses', function (Response|Throwable $answer, string $class) {
    $history = [];

    expect(fn () => followed(scriptedClient($history, $answer)))->toThrow($class, 'No.');
})->with([
    'a key' => [apiError(401, 'authentication_error'), AuthenticationException::class],
    'a session that isn\'t there' => [apiError(404, 'not_found_error'), NotFoundException::class],
    'a token exchange' => [new OAuthException(401, 'No.'), OAuthException::class],
    'the spend limit, which lasts for the month' => [apiError(429, 'rate_limit_error', 'enforced_spend_limit_reached'), RateLimitException::class],
    'a session that isn\'t there, in a gateway\'s words' => [apiError(410, 'gone'), ErrorException::class],
]);

test('follow() throws for a session deleted before its events could be sent', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream([]), sessionStatus('idle'), sessionHistory([sessionEvent('user.message', 'sevt_1')], 'page_2'), apiError(503, 'api_error'), apiError(404, 'not_found_error'));

    expect(fn () => followed($client, [], [['type' => 'user.interrupt']]))->toThrow(NotFoundException::class);
});

test('follow() ends with the session', function (array $answers, array $given) {
    $history = [];

    expect(followed(scriptedClient($history, ...$answers)))->toBe([$given, count($answers) > 3 ? [1] : []]);
})->with([
    'its status, whatever its history says' => [fn (): array => [sessionStream([]), sessionStatus('terminated'), sessionHistory([sessionEvent('agent.message', 'sevt_1')])], ['sevt_1']],
    'its history, read to the end' => [fn (): array => [sessionStream([]), sessionStatus('running'), sessionHistory([sessionEvent('session.status_terminated', 'sevt_1'), sessionEvent('session.usage', 'sevt_2')])], ['sevt_1', 'sevt_2']],
    'a deletion' => [fn (): array => [sessionStream([sessionEvent('session.deleted', 'sevt_1')]), sessionStatus('idle'), sessionHistory([])], ['sevt_1']],
    'a deletion while nothing was connected, before its first event' => [fn (): array => [sessionStream([]), sessionStatus('idle'), sessionHistory([]), apiError(404, 'not_found_error')], []],
    'a deletion while nothing was connected' => [fn (): array => [sessionStream([sessionEvent('agent.message', 'sevt_1')]), sessionStatus('idle'), sessionHistory([]), apiError(404, 'not_found_error')], ['sevt_1']],
]);

test('follow() gives a message that waited its turn twice, and once more never', function () {
    $history = [];
    $queued = sessionEvent('user.message', 'sevt_1', ['processed_at' => null]);
    $client = scriptedClient(
        $history,
        sessionStream([$queued]), sessionStatus('running'), sessionHistory([$queued]),
        sessionStream([sessionEvent('user.message', 'sevt_1'), sessionEvent('session.status_terminated', 'sevt_2')]), sessionStatus('running'), sessionHistory([$queued]),
    );

    $given = array_map(fn (SessionEvent $event): array => [$event->id, $event->processedAt !== null], iterator_to_array($client->sessions()->events()->follow('sesn_1', sleep: fn () => null)));

    expect($given)->toBe([['sevt_1', false], ['sevt_1', true], ['sevt_2', true]]);
});

test('follow() sends its events once the stream is open, and starts with them', function () {
    $history = [];
    $message = ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'Hello']]];
    $old = [sessionEvent('user.message', 'sevt_1'), sessionEvent('session.status_idle', 'sevt_2')];
    $sent = sessionEvent('user.message', 'sevt_3', ['processed_at' => null]);
    $client = scriptedClient(
        $history,
        // nothing is sent before a connection has read the history
        sessionStream([]), sessionStatus('idle'), apiError(503, 'api_error'),
        sessionStream([sessionEvent('session.status_idle', 'sevt_2'), sessionEvent('user.message', 'sevt_3')]), sessionStatus('idle'), sessionHistory($old), sessionHistory([$sent]),
        // and never again
        sessionStream([sessionEvent('session.status_terminated', 'sevt_5')]), sessionStatus('idle'), sessionHistory([...$old, sessionEvent('user.message', 'sevt_3'), sessionEvent('agent.message', 'sevt_4')]),
    );

    expect(followed($client, ['betas' => ['extra-2026-01-01']], [$message]))->toBe([['sevt_3', 'sevt_3', 'sevt_4', 'sevt_5'], [1, 1]])
        ->and(array_map(fn (array $entry): string => $entry['request']->getMethod().' '.basename($entry['request']->getUri()->getPath()), $history))->toBe([
            'GET stream', 'GET sesn_1', 'GET events',
            'GET stream', 'GET sesn_1', 'GET events', 'POST events',
            'GET stream', 'GET sesn_1', 'GET events',
        ])
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{"events":[{"type":"user.message","content":[{"type":"text","text":"Hello"}]}]}')
        ->and(sentRequest($history, 6)->getHeaderLine('anthropic-beta'))->toBe('extra-2026-01-01,managed-agents-2026-04-01');
});

test('follow() throws when its events weren\'t taken, and never sends them again', function (Response|Throwable $answer, string $class, string $status) {
    $history = [];
    $client = scriptedClient($history, sessionStream([]), sessionStatus($status), sessionHistory([]), $answer);

    expect(fn () => followed($client, [], [['type' => 'user.interrupt']]))->toThrow($class)
        ->and($history)->toHaveCount(4);
})->with([
    'refused by a session that ended' => [apiError(400, 'invalid_request_error'), BadRequestException::class, 'terminated'],
    'an overload' => [apiError(529, 'overloaded_error'), OverloadedException::class, 'idle'],
    'the spend limit' => [apiError(429, 'rate_limit_error', 'enforced_spend_limit_reached'), RateLimitException::class, 'idle'],
    'no answer' => [fn (): Throwable => guzzleUnanswered('Connection reset', new Request('POST', 'https://api.anthropic.com')), ConnectionException::class, 'idle'],
]);

test('follow() sends once, whatever the client retries', function () {
    $history = [];
    $client = scriptedFactory($history, sessionStream([]), sessionStatus('idle'), apiError(503, 'api_error'), sessionHistory([]), apiError(500, 'api_error'))
        ->withMaxRetries(2)->withRetrySleep(fn () => null)->make();

    // the history's 503 is retried, the 500 isn't
    expect(fn () => followed($client, [], [['type' => 'user.interrupt']]))->toThrow(InternalServerException::class)
        ->and($history)->toHaveCount(5);
});

test('follow() waits out a 429, which says nothing was taken, and then sends', function () {
    $history = [];
    $client = scriptedClient(
        $history,
        sessionStream([]), sessionStatus('idle'), sessionHistory([]), apiError(429, 'rate_limit_error')->withHeader('retry-after', '7'),
        // sending no longer, so this is a drop like any other
        apiError(503, 'api_error'),
        sessionStream([sessionEvent('session.status_terminated', 'sevt_2')]), sessionStatus('idle'), sessionHistory([]), sessionHistory([sessionEvent('user.interrupt', 'sevt_1')]),
    );

    expect(followed($client, [], [['type' => 'user.interrupt']]))->toBe([['sevt_1', 'sevt_2'], [7, 2]]);
});

test('follow() leaves out the previews of what the history already gave', function () {
    $history = [];
    $start = fn (string $id): array => ['type' => 'event_start', 'event' => ['type' => 'agent.message', 'id' => $id]];
    $request = fn (string $id): array => sessionEvent('span.model_request_start', $id);
    $end = fn (string $id, string $of): array => sessionEvent('span.model_request_end', $id, ['model_request_start_id' => $of]);
    $listed = [$request('sevt_1'), sessionEvent('agent.message', 'sevt_2'), $end('sevt_3', 'sevt_1'), $request('sevt_4'), $end('sevt_6', 'sevt_4'), $request('sevt_7'), sessionEvent('agent.message', 'sevt_8')];
    $client = scriptedClient(
        $history,
        sessionStream([
            // whole in the history
            $request('sevt_1'), $start('sevt_2'), previewDelta('sevt_2', 'Old'), sessionEvent('agent.message', 'sevt_2'), $end('sevt_3', 'sevt_1'),
            // failed before its message, as the history says
            $request('sevt_4'), $start('sevt_5'), previewDelta('sevt_5', 'Lost'), $end('sevt_6', 'sevt_4'),
            // whole in the history, which stops before its request's end
            $request('sevt_7'), $start('sevt_8'), previewDelta('sevt_8', 'Whole'), sessionEvent('agent.message', 'sevt_8'), $end('sevt_9', 'sevt_7'),
            // under way
            $request('sevt_10'), $start('sevt_11'), previewDelta('sevt_11', 'New'), sessionEvent('session.status_terminated', 'sevt_12'),
        ]),
        sessionStatus('running'),
        sessionHistory($listed),
    );
    $previews = new SessionPreviews;
    $given = [];

    foreach ($client->sessions()->events()->follow('sesn_1', ['event_deltas' => ['agent.message']]) as $event) {
        $previews->add($event);
        $given[] = $event->id ?? $event->type.' '.$event->eventId;
    }

    expect($given)->toBe([...array_column($listed, 'id'), 'sevt_9', 'sevt_10', 'event_start sevt_11', 'event_delta sevt_11', 'sevt_12'])
        ->and($previews->all())->toBe(['sevt_11' => 'New']);
});

test('leaving the loop closes the connection', function (int $events) {
    $history = [];
    $closed = 0;
    $body = FnStream::decorate(Utils::streamFor(sessionFrames([sessionEvent('session.status_idle', 'sevt_2'), sessionEvent('user.message', 'sevt_3')])), ['close' => function () use (&$closed): void {
        $closed++;
    }]);
    $client = scriptedClient($history, sessionStream($body), sessionStatus('running'), sessionHistory([sessionEvent('user.message', 'sevt_1')]));

    foreach ($client->sessions()->events()->follow('sesn_1') as $event) {
        if (--$events === 0) {
            break;
        }
    }

    unset($event);

    expect($closed)->toBeGreaterThan(0);
})->with(['in the history' => 1, 'on the stream' => 2]);

test('what a pause throws ends follow()', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream([]), sessionStatus('running'), sessionHistory([]));

    expect(fn () => iterator_to_array($client->sessions()->events()->follow('sesn_1', sleep: fn () => throw new DomainException('Time is up.'))))->toThrow(DomainException::class, 'Time is up.');
});

test('the fake records events, and follows a session to its end', function () {
    $fake = new ClientFake;

    expect(sessionEventIds(iterator_to_array($fake->sessions()->events()->follow('sesn_1', ['event_deltas' => ['agent.message']]))))->toBe(['sevt_011CZkZGPp1iBcp4kaQSihUm', 'sevt_011CZkZHPq1jCdq5mbRTjiVn', 'sevt_fake_terminated']);

    $given = iterator_to_array($fake->sessions()->events()->follow('sesn_1', send: [['type' => 'user.interrupt']]));

    expect(sessionEventIds($given))->toBe(['sevt_fake_sent', 'sevt_fake_terminated'])
        ->and($fake->sessions()->events()->send('sesn_1', ['events' => [['type' => 'user.interrupt']]])->data)->toHaveCount(1)
        ->and(iterator_to_array($fake->sessions()->events()->iterate('sesn_1')))->toHaveCount(2);

    $fake->assertSent(SessionEvents::class, 7);
    $fake->assertSent(Sessions::class, fn (string $method, string $sessionId): bool => $method === 'retrieve' && $sessionId === 'sesn_1');
    $fake->assertSent(SessionEvents::class, fn (string $method, string $sessionId, array $parameters): bool => $method === 'send' && $parameters['events'][0]['type'] === 'user.interrupt');
    $fake->assertSent(SessionEvents::class, fn (string $method, string $sessionId, array $parameters): bool => $method === 'stream' && $parameters === ['event_deltas' => ['agent.message']]);
});

test('a fake stream sends the events given, and ends the session after them unless they do', function () {
    $idle = sessionEvent('session.status_idle', 'sevt_1', ['stop_reason' => ['type' => 'end_turn']]);
    $call = SessionEvent::from(sessionEvent('agent.custom_tool_use', 'sevt_2', ['name' => 'get_time', 'input' => new ArrayObject]));
    $stream = SessionEventStream::fake([$idle, $call], ['request-id' => 'req_1']);
    $events = iterator_to_array($stream);

    expect(sessionEventIds($events))->toBe(['sevt_1', 'sevt_2', 'sevt_fake_terminated'])
        ->and($events[0]->stopReason)->toBe('end_turn')
        ->and(json_encode($events[1]->toArray()['input']))->toBe('{}')
        ->and($stream->meta()->requestId)->toBe('req_1')
        ->and(sessionEventIds(SessionEventStream::fake([$idle, sessionEvent('session.deleted', 'sevt_3')])))->toBe(['sevt_1', 'sevt_3'])
        ->and(sessionEventIds(SessionEventStream::fake(Utils::streamFor(sessionFrames([$idle]))->detach())))->toBe(['sevt_1']);
});

test('a fake with a session of its own is followed over its queue, which says when it runs out', function () {
    $fake = new ClientFake([
        SessionEventStream::fake(Utils::streamFor(sessionFrames([sessionEvent('session.status_idle', 'sevt_2')]))->detach()),
        SessionResponse::fake(['status' => 'running']),
        SessionEventListResponse::fake(['data' => [sessionEvent('user.message', 'sevt_1')]]),
    ]);
    $given = [];

    expect(function () use ($fake, &$given): void {
        foreach ($fake->sessions()->events()->follow('sesn_1') as $event) {
            $given[] = $event->id;
        }
    })->toThrow(RuntimeException::class, 'No fake responses left')
        ->and($given)->toContain('sevt_1', 'sevt_2');
});

test('a fake that never ends a session says so, where the client would go on', function () {
    $fake = new ClientFake;
    // read to its end by the first loop, and given again
    $fake->respondTo([SessionEvents::class, 'stream'], SessionEventStream::fake());

    expect(iterator_to_array($fake->sessions()->events()->follow('sesn_1')))->toHaveCount(3)
        ->and(fn () => iterator_to_array($fake->sessions()->events()->follow('sesn_1')))->toThrow(RuntimeException::class, 'follow() connected 100 times');
});

test('a timeout while a stream is read by hand is the caller\'s', function () {
    $history = [];
    $client = scriptedClient($history, sessionStream(stallingBody([sessionFrames([]), null, null], timesOut: true)));

    expect(fn () => sessionEventIds($client->sessions()->events()->stream('sesn_1')))->toThrow(TimeoutException::class);
});

test('a fake\'s tool runner answers the call its history holds, without its pauses, and ends', function () {
    $fake = new ClientFake;
    $fake->respondTo([SessionEvents::class, 'list'], SessionEventListResponse::fake(['data' => [
        sessionEvent('agent.custom_tool_use', 'sevt_1', ['name' => 'find_order', 'input' => ['number' => '1234'], 'evaluated_permission' => 'allow']),
        sessionEvent('session.status_idle', 'sevt_2', ['stop_reason' => ['type' => 'requires_action', 'event_ids' => ['sevt_1']]]),
    ]]));
    $started = microtime(true);
    $runner = $fake->sessions()->events()->toolRunner('sesn_1', [Tool::make('find_order', fn (string $number): string => "Order {$number} has shipped.")]);

    expect($runner->runUntilDone())->toBe('requires_action')
        ->and(microtime(true) - $started)->toBeLessThan(2);

    $fake->assertSentTimes(SessionEvents::class, 1, fn (string $method, string $sessionId, array $parameters): bool => $method === 'send' && $sessionId === 'sesn_1' && $parameters['events'] === [
        ['type' => 'user.custom_tool_result', 'custom_tool_use_id' => 'sevt_1', 'content' => [['type' => 'text', 'text' => 'Order 1234 has shipped.']], 'is_error' => false],
    ]);

    // one with nothing set up, and one that never ends
    expect((new ClientFake)->sessions()->events()->toolRunner('sesn_1')->runUntilDone())->toBe('idle')
        ->and(fn () => (new ClientFake)->respondTo(Sessions::class, SessionResponse::fake(['status' => 'running']))->sessions()->events()->toolRunner('sesn_1')->runUntilDone())->toThrow(RuntimeException::class, 'looked at the session 1,000 times');

    $fake->sessions()->events()->finish('sesn_1', 'sevt_9', new ToolError('It failed.'));
    $fake->assertSent(SessionEvents::class, fn (string $method, string $sessionId, array $parameters): bool => $method === 'send' && ($parameters['events'][0]['is_error'] ?? null) === true && $parameters['events'][0]['content'][0]['text'] === 'It failed.');
});
