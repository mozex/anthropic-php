<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Responses\Concerns\ReadsReadyBytes;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\ChunkedBodyStream;
use GuzzleHttp\Handler\TransportStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

// Guzzle 7 and 8 differ in what they throw and in what a stream's body does, so these send real requests to a server of
// their own through the installed one, and expect the same of both.

/**
 * A server's answer that streams the start of a message and one word, then runs the code.
 */
function answeringStream(string $then): string
{
    $events = [
        '{"type":"message_start","message":{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-4-6","content":[],"stop_reason":null,"stop_sequence":null,"usage":{"input_tokens":25,"output_tokens":1}}}',
        '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}',
        '{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Hello"}}',
    ];
    $chunks = implode('', array_map(fn (string $event): string => '$chunk('.var_export("data: {$event}\n\n", true).');', $events));

    return answeringServer('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");'.$chunks.$then);
}

function guzzleTestClient(string $baseUri, int|float $timeout = 10): Client
{
    return Anthropic::factory()->withApiKey('foo')->withBaseUri($baseUri)->withTimeout($timeout)->withMaxRetries(0)->make();
}

$message = ['model' => 'claude-sonnet-4-6', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]];

test('a stream cut off partway ends, not completed, with what it had', function (Closure $client) use ($message) {
    $stream = $client(answeringStream(''))->messages()->createStreamed($message);

    expect($stream->finalText())->toBe('Hello')
        ->and($stream->completed())->toBeFalse()
        // read again, it's still at its end
        ->and(iterator_to_array($stream, false))->toBe([]);
})->with([
    'read as it is' => [fn (string $baseUri): Client => guzzleTestClient($baseUri)],
    'behind the refusal fallback' => [fn (string $baseUri): Client => Anthropic::factory()->withApiKey('foo')->withBaseUri($baseUri)->withTimeout(10)->withMiddleware(new RefusalFallbackMiddleware(['claude-opus-4-6']))->make()],
]);

test('a stream that goes silent throws after twice the timeout, whoever built the client', function (Closure $client) use ($message) {
    $stream = $client(answeringStream('sleep(30);'))->messages()->createStreamed($message);
    $started = microtime(true);

    expect(fn () => $stream->finalMessage())->toThrow(TimeoutException::class, 'The stream timed out')
        ->and(microtime(true) - $started)->toBeLessThan(10);
})->with([
    'the factory' => [fn (string $baseUri): Client => guzzleTestClient($baseUri, 1)],
    'you' => [fn (string $baseUri): Client => Anthropic::factory()->withApiKey('foo')->withBaseUri($baseUri)->withHttpClient(new GuzzleClient(['timeout' => 1]))->make()],
]);

test('a download cut off partway throws', function () {
    $baseUri = answeringServer('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n".str_repeat("x", 400));');

    expect(fn () => guzzleTestClient($baseUri)->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w')->getContents())
        ->toThrow(TransporterException::class, 'The download was cut off: 400 of 1000 bytes arrived.');
});

test('a connection closed without an answer throws a ConnectionException', function (Closure $send) {
    expect(fn () => $send(guzzleTestClient(answeringServer(''))))->toThrow(ConnectionException::class);
})->with([
    'a request' => [fn (Client $client) => $client->messages()->create($message)],
    'a stream' => [fn (Client $client) => $client->messages()->createStreamed($message)],
]);

test('a body Guzzle decodes itself is read as it arrives, not a byte at a time', function () {
    $pair = stream_socket_pair(DIRECTORY_SEPARATOR === '\\' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_timeout($pair[1], 1);
    $body = new ChunkedBodyStream(new TransportStream(Utils::streamFor($pair[1])));
    $reader = new class
    {
        use ReadsReadyBytes;

        public function read(StreamInterface $body): ?string
        {
            return self::readReady($body);
        }
    };
    $event = "data: {\"type\":\"ping\"}\n\n";

    foreach ([1, 40] as $events) {
        fwrite($pair[0], str_repeat(dechex(strlen($event))."\r\n{$event}\r\n", $events));

        expect($reader->read($body))->toBe(str_repeat($event, $events))
            ->and($body->getMetadata('timed_out'))->toBeFalse();
    }

    // cut off before its last chunk
    fclose($pair[0]);
    expect($reader->read($body))->toBeNull()->and($reader->read($body))->toBeNull();
})->skip(! class_exists(ChunkedBodyStream::class), 'Guzzle 7 leaves the chunks to PHP.');
