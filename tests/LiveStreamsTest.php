<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Platforms\Bedrock;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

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
