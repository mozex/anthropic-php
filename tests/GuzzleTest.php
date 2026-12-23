<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\ChunkedBodyStream;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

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

test('a stream is told its timeout as the time it may be silent, on Guzzle 8 only and unless the client says otherwise', function (array $config, ?float $expected) use ($message) {
    $handler = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], "data: {\"type\":\"message_stop\"}\n\n")]);

    Anthropic::factory()->withApiKey('foo')->withHttpClient(new GuzzleClient(['handler' => $handler, ...$config]))->make()->messages()->createStreamed($message);

    expect($handler->getLastOptions()['read_timeout'] ?? null)->toBe(ClientInterface::MAJOR_VERSION >= 8 ? $expected : ($config['read_timeout'] ?? null));
})->with([
    'its timeout' => [['timeout' => 1.2], 1.2],
    'one of its own' => [['timeout' => 1.2, 'read_timeout' => 5.0], 5.0],
    'no timeout' => [[], null],
    'none on purpose' => [['timeout' => 0], null],
]);

test('a download cut off partway throws', function () {
    $baseUri = answeringServer('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n".str_repeat("x", 400));');

    expect(fn () => guzzleTestClient($baseUri)->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w')->getContents())
        ->toThrow(TransporterException::class, 'The download was cut off: 400 of 1000 bytes arrived.');
});

test('a reply cut off partway throws a TransporterException', function () use ($message) {
    $baseUri = answeringServer('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n{\"id\":");');

    expect(fn () => guzzleTestClient($baseUri)->messages()->create($message))->toThrow(function (TransporterException $exception) {
        expect($exception)->not->toBeInstanceOf(ConnectionException::class);
    });
});

test('a connection closed without an answer throws a ConnectionException', function (Closure $send) {
    expect(fn () => $send(guzzleTestClient(answeringServer(''))))->toThrow(ConnectionException::class);
})->with([
    'a request' => [fn (Client $client) => $client->messages()->create($message)],
    'a stream' => [fn (Client $client) => $client->messages()->createStreamed($message)],
]);

test('an error answer to a stream is the API\'s, though it was cut off or went silent', function (string $framing, string $body, string $then) use ($message) {
    $baseUri = answeringServer('fwrite($c, "HTTP/1.1 529 Overloaded\r\nContent-Type: application/json\r\nConnection: close\r\n'.$framing.'\r\n\r\n'.$body.'");'.$then);

    expect(fn () => guzzleTestClient($baseUri, 1)->messages()->createStreamed($message))->toThrow(OverloadedException::class, 'Overloaded');
})->with([
    'shorter than its length' => ['Content-Length: 500', '{\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}', ''],
    'without its last chunk' => ['Transfer-Encoding: chunked', '4b\r\n{\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\r\n', ''],
    'silent before its end' => ['Content-Length: 500', '{\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}', 'sleep(30);'],
]);

test('batch results cut off between two lines throw once Guzzle says so', function () {
    $line = json_encode(['custom_id' => 'request-1', 'result' => ['type' => 'expired']]);
    $results = guzzleTestClient(answeringServer('fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/x-jsonl\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");$chunk('.var_export("{$line}\n", true).');'))
        ->batches()->results('msgbatch_01HkcTjaV5uDC8jWR4ZsDV8d')->getIterator();

    expect($results->current()->customId)->toBe('request-1');

    // before 8.3, Guzzle can't tell the end from a connection that closed
    class_exists(ChunkedBodyStream::class)
        ? expect(fn () => $results->next())->toThrow(TransporterException::class, 'cut off before their end')
        : expect($results->next())->toBeNull()->and($results->valid())->toBeFalse();
});

test('a stream already here is read in a few reads, though a middleware wrapped its body', function () use ($message) {
    $reads = 0;
    $stack = HandlerStack::create();
    $stack->push(Middleware::mapResponse(function (ResponseInterface $response) use (&$reads): ResponseInterface {
        $body = $response->getBody();

        return $response->withBody(FnStream::decorate($body, ['read' => function (int $length) use ($body, &$reads): string {
            $reads++;

            return $body->read($length);
        }]));
    }));
    $then = 'for ($i = 0; $i < 200; $i++) { $chunk('.var_export("data: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\" word\"}}\n\n", true).'); }';
    $stream = Anthropic::factory()->withApiKey('foo')->withBaseUri(answeringStream($then))->withHttpClient(new GuzzleClient(['handler' => $stack, 'timeout' => 10]))->make()
        ->messages()->createStreamed($message);
    usleep(300_000);

    // over 20,000 bytes
    expect($stream->finalText())->toBe('Hello'.str_repeat(' word', 200))
        ->and($reads)->toBeLessThan(1000);
});
