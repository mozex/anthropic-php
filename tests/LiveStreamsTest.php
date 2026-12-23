<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\EventStream;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

// PHP's HTTP streams keep a read of an answer sent in chunks (`Transfer-Encoding: chunked`, as the API streams) waiting
// for the whole length asked for. These read a real socket behind the same `dechunk` filter, where a read that waits
// for an event not sent yet times out.

/**
 * A connection's two ends: what sends one HTTP chunk, and the body a client reads.
 *
 * @return array{0: Closure(string): void, 1: resource}
 */
function chunkedConnection(): array
{
    $pair = stream_socket_pair(DIRECTORY_SEPARATOR === '\\' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

    if ($pair === false) {
        throw new RuntimeException('No socket pair.');
    }

    [$server, $body] = $pair;
    stream_filter_append($body, 'dechunk', STREAM_FILTER_READ);
    stream_set_timeout($body, 1);

    return [function (string $chunk) use ($server): void {
        fwrite($server, dechex(strlen($chunk))."\r\n{$chunk}\r\n");
    }, $body];
}

/**
 * The Messages stream of the fixture, an event each.
 *
 * @return list<string>
 */
function liveStreamEvents(): array
{
    $events = explode("\n\n", trim(str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/Helpers/Streams/MessagesCompletionCreate.txt'))));

    return array_map(fn (string $event): string => "{$event}\n\n", $events);
}

/**
 * The types of the events a client's stream gives as each is sent, the first `$held` sent at once: `waited` for one
 * whose read went on until the connection timed out.
 *
 * @param  Closure(ResponseInterface): Client  $client  the client the answer goes to
 * @param  Closure(string): string  $encode
 * @return array{0: list<string>, 1: list<string>} the types sent and the types read, each before the next was sent
 */
function liveStreamTypes(Closure $client, string $contentType, Closure $encode, int $held = 1): array
{
    [$send, $body] = chunkedConnection();
    $events = array_values(array_filter(liveStreamEvents(), fn (string $event): bool => ! str_contains($event, 'event: ping') && ! str_contains($event, 'event: message_stop')));
    $types = array_map(fn (string $event): string => substr(strtok($event, "\n"), strlen('event: ')), $events);
    array_map(fn (string $event) => $send($encode($event)), array_slice($events, 0, $held));

    $stream = $client(new Response(200, ['Content-Type' => $contentType], Utils::streamFor($body)))
        ->messages()->createStreamed(['model' => 'claude-sonnet-4-6', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]])
        ->getIterator();
    $read = [];

    foreach ($events as $index => $event) {
        if ($index >= $held) {
            $send($encode($event));
        }

        $index === 0 ? $stream->rewind() : $stream->next();
        $type = $stream->current()->type;
        $read[] = stream_get_meta_data($body)['timed_out'] ? 'waited' : $type;
    }

    return [$types, $read];
}

/**
 * A network body whose reads fail where null is queued, as PHP's do on a timeout or a broken connection.
 *
 * @param  list<string|null>  $pieces
 */
function stallingBody(array $pieces, bool $timesOut): StreamInterface
{
    return FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
        'read' => function (int $length) use (&$pieces): string {
            if ($pieces === []) {
                return '';
            }

            $piece = array_shift($pieces);

            if ($piece === null) {
                throw new RuntimeException('Unable to read from stream');
            }

            if (strlen($piece) > $length) {
                array_unshift($pieces, substr($piece, $length));
            }

            return substr($piece, 0, $length);
        },
        'eof' => function () use (&$pieces): bool {
            return $pieces === [];
        },
        'getMetadata' => fn (?string $key = null): mixed => ['unread_bytes' => 0, 'timed_out' => $timesOut][$key] ?? null,
    ]);
}

test('a stream silent for longer than the timeout goes on, and one silent for twice as long fails', function (Closure $read, string $first, string $second) {
    expect($read(stallingBody([$first, null, $second], timesOut: true)))->toBe(2)
        ->and(fn () => $read(stallingBody([$first, null, null, $second], timesOut: true)))->toThrow(TimeoutException::class, 'The stream timed out')
        // a connection that broke isn't read again
        ->and(fn () => $read(stallingBody([$first, null, $second], timesOut: false)))->toThrow(RuntimeException::class, 'Unable to read from stream');
})->with([
    'the API\'s' => [
        fn (StreamInterface $body): int => count(iterator_to_array(new StreamResponse(CreateStreamedResponse::class, new Response(200, [], $body)), false)),
        "event: content_block_stop\ndata: {\"type\": \"content_block_stop\", \"index\": 0}\n\n",
        "event: content_block_stop\ndata: {\"type\": \"content_block_stop\", \"index\": 1}\n\n",
    ],
    'Bedrock\'s' => [
        function (StreamInterface $body): int {
            $frames = new EventStream($body);

            for ($count = 0; $frames->next() !== null; $count++);

            return $count;
        },
        fn () => eventStreamFrame([], '{}'),
        fn () => eventStreamFrame([], '[]'),
    ],
]);

test('a download that goes silent throws the timeout, and one whose connection broke what the HTTP client said', function () {
    $download = fn (bool $timesOut): StreamInterface => Anthropic::factory()->withApiKey('foo')
        ->withStreamHandler(fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/pdf'], stallingBody(['%PDF', null], $timesOut)))->make()
        ->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w');

    expect(fn () => $download(true)->getContents())->toThrow(TimeoutException::class, 'The download timed out')
        ->and(fn () => $download(false)->getContents())->toThrow(RuntimeException::class, 'Unable to read from stream');
});

test('a Bedrock stream that goes silent throws the timeout, not an error of the API', function () {
    $body = stallingBody([bedrockEventStream(liveStreamEvents()[0]), null, null], timesOut: true);
    $stream = Anthropic::factory()->withPlatform(new Bedrock(apiKey: 'bedrock-token', region: 'us-east-1'))
        ->withStreamHandler(fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/vnd.amazon.eventstream'], $body))->make()
        ->messages()->createStreamed(['model' => 'claude-sonnet-4-6', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]]);

    expect(fn () => iterator_to_array($stream))->toThrow(TimeoutException::class, 'The stream timed out');
});

test('a stream already here is read in a few reads, not a byte at a time', function () {
    [$send, $connection] = chunkedConnection();
    $events = implode('', liveStreamEvents());
    $send($events);
    $reads = 0;
    $body = Utils::streamFor($connection);
    $stream = new StreamResponse(CreateStreamedResponse::class, new Response(200, [], FnStream::decorate($body, ['read' => function (int $length) use ($body, &$reads): string {
        $reads++;

        return $body->read($length);
    }])));

    expect(iterator_to_array($stream, false))->toHaveCount(6)
        ->and(strlen($events))->toBeGreaterThan(500)
        ->and($reads)->toBeLessThan(10);
});

test('a stream sent in chunks gives each event as it arrives', function () {
    [$sent, $read] = liveStreamTypes(
        fn (ResponseInterface $answer): Client => Anthropic::factory()->withApiKey('foo')->withStreamHandler(fn (): ResponseInterface => $answer)->make(),
        'text/event-stream',
        fn (string $event): string => $event,
    );

    expect($read)->toBe($sent)->and($read)->toHaveCount(6);
});

test('a stream behind the refusal fallback gives each event as it arrives', function () {
    [$sent, $read] = liveStreamTypes(
        fn (ResponseInterface $answer): Client => Anthropic::factory()->withApiKey('foo')->withStreamHandler(fn (): ResponseInterface => $answer)->withMiddleware(new RefusalFallbackMiddleware(['claude-opus-4-6']))->make(),
        'text/event-stream',
        fn (string $event): string => $event,
        // the start waits for the first block
        held: 2,
    );

    expect($read)->toBe($sent);
});

test('a Bedrock stream gives each event as it arrives', function () {
    [$sent, $read] = liveStreamTypes(
        fn (ResponseInterface $answer): Client => Anthropic::factory()->withPlatform(new Bedrock(apiKey: 'bedrock-token', region: 'us-east-1'))->withStreamHandler(fn (): ResponseInterface => $answer)->make(),
        'application/vnd.amazon.eventstream',
        bedrockEventStream(...),
    );

    expect($read)->toBe($sent);
});
