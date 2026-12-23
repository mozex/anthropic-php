<?php

declare(strict_types=1);

use Anthropic\Exceptions\ApiTimeoutException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InternalServerException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Platforms\BedrockStream;
use Anthropic\Platforms\EventStream;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

// AWS's event stream vectors (tests/Helpers/EventStream/NOTICE.md) and a composed Bedrock stream whose chunks carry
// a Messages stream from the docs.

/**
 * A vector's encoded bytes and its decoded form.
 *
 * @return array{0: string, 1: mixed}
 */
function eventStreamVector(string $name): array
{
    $directory = __DIR__.'/../Helpers/EventStream/';

    return [(string) file_get_contents("{$directory}{$name}.bin"), json_decode((string) file_get_contents("{$directory}{$name}.json"), true)];
}

/**
 * A body that answers every read with one byte and calls itself ended as its last byte goes, as a network body can.
 */
function trickleBody(string $bytes): StreamInterface
{
    $stream = Utils::streamFor($bytes);

    return FnStream::decorate($stream, [
        'read' => fn (int $length): string => $stream->read(1),
        'eof' => fn (): bool => $stream->tell() >= strlen($bytes),
    ]);
}

test('AWS\'s positive vectors decode to their documented frames', function (string $name) {
    [$bytes, $expected] = eventStreamVector("positive-{$name}");

    $frame = (new EventStream(Utils::streamFor($bytes)))->next();

    // the vectors write strings, bytes and UUIDs as base64, and a checksum as a signed 32-bit integer
    $headers = array_map(fn (array $header): array => [
        'name' => $header['name'],
        'type' => $header['type'],
        'value' => in_array($header['type'], [6, 7, 9], true) ? base64_decode((string) $header['value']) : $header['value'],
    ], $expected['headers'] ?? []);

    expect($frame)->toBe([
        'total_length' => $expected['total_length'],
        'headers_length' => $expected['headers_length'],
        'prelude_crc' => $expected['prelude_crc'] & 0xFFFFFFFF,
        'headers' => $headers,
        'payload' => base64_decode((string) $expected['payload']),
        'message_crc' => $expected['message_crc'] & 0xFFFFFFFF,
    ])
        // the test helper encodes them back byte for byte, so the composed Bedrock streams below are well formed
        ->and(eventStreamFrame($headers, base64_decode((string) $expected['payload'])))->toBe($bytes);
})->with(['all_headers', 'empty_message', 'int32_header', 'payload_no_headers', 'payload_one_str_header']);

test('AWS\'s negative vectors throw their documented errors', function (string $name) {
    $directory = __DIR__.'/../Helpers/EventStream/';
    $bytes = (string) file_get_contents("{$directory}negative-{$name}.bin");
    // the negative vectors' expected errors are plain text
    $expected = trim((string) file_get_contents("{$directory}negative-{$name}.json"));

    expect($expected)->not->toBe('')
        ->and(fn () => (new EventStream(Utils::streamFor($bytes)))->next())->toThrow(RuntimeException::class, $expected);
})->with(['corrupted_header_len', 'corrupted_headers', 'corrupted_length', 'corrupted_payload']);

test('frames read one byte at a time, ended between frames, and a stream ending inside one throws', function () {
    $one = eventStreamVector('positive-payload_one_str_header')[0];
    $frames = new EventStream(trickleBody($one.$one));

    expect($frames->next()['payload'])->toBe("{'foo':'bar'}")
        ->and($frames->next()['payload'])->toBe("{'foo':'bar'}")
        ->and($frames->next())->toBeNull()
        ->and(fn () => (new EventStream(Utils::streamFor(substr($one, 0, 30))))->next())->toThrow(RuntimeException::class, 'ended inside a message')
        ->and(fn () => (new EventStream(Utils::streamFor(substr($one, 0, 5))))->next())->toThrow(RuntimeException::class, 'ended inside a message');
});

test('a Bedrock stream reads as the Messages events it carries, chunk by chunk', function () {
    $events = (string) file_get_contents(__DIR__.'/../Helpers/Streams/MessagesCompletionCreate.txt');
    $first = new StreamResponse(CreateStreamedResponse::class, new Response(200, ['Content-Type' => 'text/event-stream'], $events));
    $bedrock = new StreamResponse(CreateStreamedResponse::class, new Response(200, ['Content-Type' => 'text/event-stream'], new BedrockStream(trickleBody(bedrockEventStream($events)))));

    expect($bedrock->finalMessage()->toArray())->toBe($first->finalMessage()->toArray());
});

test('a Bedrock stream reads one event at a time', function () {
    $events = "event: ping\ndata: {\"type\": \"ping\"}\n\nevent: message_stop\ndata: {\"type\": \"message_stop\"}\n\n";
    $stream = new BedrockStream(Utils::streamFor(bedrockEventStream($events)));

    expect($stream->read(65536))->toBe("event: ping\ndata: {\"type\": \"ping\"}\n\n")
        ->and($stream->read(10))->toBe('event: mes')
        // as the client's other spliced streams count it
        ->and($stream->tell())->toBe(46)
        ->and($stream->read(65536))->toBe("sage_stop\ndata: {\"type\": \"message_stop\"}\n\n")
        ->and($stream->read(65536))->toBe('')
        ->and($stream->eof())->toBeTrue();
});

test('a Bedrock exception ends the stream as the Messages API\'s error, its type mapped', function (array $headers, string $payload, string $class, string $message) {
    $events = "event: message_start\ndata: {\"type\": \"message_start\", \"message\": {\"id\": \"msg_1nZdL29xx5MUA1yADyHTEsnR8uuvGzszyY\", \"type\": \"message\", \"role\": \"assistant\", \"content\": [], \"model\": \"claude-sonnet-4-6\", \"stop_reason\": null, \"stop_sequence\": null, \"usage\": {\"input_tokens\": 25, \"output_tokens\": 1}}}\n";
    $body = bedrockEventStream($events, eventStreamFrame($headers, $payload));
    $stream = new StreamResponse(CreateStreamedResponse::class, new Response(200, ['Content-Type' => 'text/event-stream'], new BedrockStream(Utils::streamFor($body))));

    expect(fn () => iterator_to_array($stream))->toThrow($class, $message);
})->with([
    // composed: Bedrock's exception frames
    'throttling' => [[['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'throttlingException'], ['name' => ':content-type', 'type' => 7, 'value' => 'application/json']], '{"message":"Too many requests, please wait before trying again."}', RateLimitException::class, 'throttlingException: Too many requests'],
    'unavailable' => [[['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'serviceUnavailableException']], '{"message":"Bedrock is unable to process your request."}', OverloadedException::class, 'serviceUnavailableException: Bedrock is unable'],
    'the model timed out' => [[['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'modelTimeoutException']], '{"message":"Model has timed out."}', ApiTimeoutException::class, 'modelTimeoutException: Model has timed out.'],
    'the model failed' => [[['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'modelStreamErrorException']], '{"message":"The system encountered an unexpected error."}', InternalServerException::class, 'modelStreamErrorException: The system encountered'],
    'an unknown exception' => [[['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'someNewException']], '{"message":"Something new."}', ErrorException::class, 'Something new.'],
    'an error frame' => [[['name' => ':message-type', 'type' => 7, 'value' => 'error'], ['name' => ':error-code', 'type' => 7, 'value' => 'InternalFailure'], ['name' => ':error-message', 'type' => 7, 'value' => 'The request failed.']], '', ErrorException::class, 'The request failed.'],
]);

test('nothing after a Bedrock exception is read', function () {
    $exception = eventStreamFrame([['name' => ':message-type', 'type' => 7, 'value' => 'exception'], ['name' => ':exception-type', 'type' => 7, 'value' => 'throttlingException']], '{"message":"Too many requests"}');
    $after = bedrockEventStream("data: {\"type\": \"message_stop\"}\n");
    $stream = new BedrockStream(Utils::streamFor($exception.$after));

    expect($stream->getContents())->toBe("event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"rate_limit_error\",\"message\":\"throttlingException: Too many requests\"}}\n\n");
});

test('reading nothing from a Bedrock stream reads nothing from its body', function () {
    $stream = new BedrockStream(FnStream::decorate(Utils::streamFor(''), ['read' => fn (int $length): string => throw new LogicException('read')]));

    expect($stream->read(0))->toBe('');
});

test('a Bedrock stream that doesn\'t decode ends with an api_error, and a frame that carries no event is skipped', function () {
    $start = eventStreamFrame([['name' => ':message-type', 'type' => 7, 'value' => 'event'], ['name' => ':event-type', 'type' => 7, 'value' => 'initial-response']], '{}');
    $broken = substr(bedrockEventStream("data: {\"type\": \"ping\"}\n"), 0, -1).'x';
    $stream = new BedrockStream(Utils::streamFor($start.$broken));

    expect($stream->getContents())->toBe("event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"api_error\",\"message\":\"Message checksum mismatch\"}}\n\n")
        ->and($stream->eof())->toBeTrue()
        ->and((string) new BedrockStream(Utils::streamFor('')))->toBe('');
});
