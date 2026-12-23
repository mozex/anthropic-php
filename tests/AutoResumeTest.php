<?php

declare(strict_types=1);

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Factory;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Resumption\AutoResume;
use Anthropic\Resumption\PausedTurn;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

dataset('modes', ['whole' => [false], 'streamed' => [true]]);

const GUIDE = 'An index speeds up a query. It costs a write.';

/**
 * @return array<string, mixed>
 */
function thought(): array
{
    return ['type' => 'thinking', 'thinking' => 'Plan the guide.', 'signature' => 'EqQBCgIYAhIM'];
}

function overloadedResume(): Response
{
    return new Response(529, ['Content-Type' => 'application/json', 'request-id' => 'req_overloaded'], '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}');
}

function lostConnection(): NetworkExceptionInterface
{
    return new class('Connection reset by peer') extends RuntimeException implements NetworkExceptionInterface
    {
        public function getRequest(): RequestInterface
        {
            return new Request('POST', 'https://api.anthropic.com/v1/messages');
        }
    };
}

test('a turn cut twice inside a block comes back as one reply', function (bool $streamed) {
    $http = new ResumableClient(
        resumable('max_tokens', [thought(), ['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        resumable('server_timeout', [['type' => 'text', 'text' => GUIDE]], 'token-2', cut: 20, replayed: 6),
        resumable('end_turn', [['type' => 'text', 'text' => GUIDE], ['type' => 'text', 'text' => ' The end.']], replayed: 20),
    );

    [$reply, $events] = $http->ask($streamed);

    expect($reply->stop_reason)->toBe('end_turn')
        ->and($reply->resumptionToken())->toBeNull()
        ->and($reply->incomplete_content)->toBe([])
        ->and($reply->toArray()['content'])->toBe([thought(), ['type' => 'text', 'text' => GUIDE], ['type' => 'text', 'text' => ' The end.']])
        ->and($http->requests)->toHaveCount(3);

    $question = ['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'];
    $partial = ['role' => 'assistant', 'content' => [thought()]];

    expect($http->body(0)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(0)['messages'])->toBe([$question])
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['messages'])->toBe([$question, $partial])
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-2'])
        ->and($http->body(2)['messages'])->toBe([$question, $partial]);

    foreach ($http->requests as $index => $request) {
        expect($request->getHeaderLine('anthropic-beta'))->toBe('resumption-2026-10-08')
            ->and(array_diff_key($http->body($index), ['messages' => 1, 'resumption' => 1]))->toBe(array_diff_key($http->body(0), ['messages' => 1, 'resumption' => 1]));
    }

    if ($streamed) {
        // each block is started and stopped once, in order, and nothing is shown twice
        $edges = array_values(array_filter($events, fn (array $event): bool => in_array($event['type'], ['content_block_start', 'content_block_stop'], true)));

        expect(shownBy($events))->toBe(GUIDE.' The end.')
            ->and(array_map(fn (array $event): string => $event['type'].' '.$event['index'], $edges))->toBe([
                'content_block_start 0', 'content_block_stop 0', 'content_block_start 1', 'content_block_stop 1', 'content_block_start 2', 'content_block_stop 2',
            ])
            ->and(array_count_values(array_column($events, 'type'))['message_start'])->toBe(1);
    }
})->with('modes');

test('the usage is the whole turn\'s, with every request in its iterations', function (bool $streamed) {
    $cached = ['input_tokens' => 100, 'output_tokens' => 40, 'cache_creation_input_tokens' => 7, 'cache_read_input_tokens' => 3, 'cache_creation' => ['ephemeral_5m_input_tokens' => 7, 'ephemeral_1h_input_tokens' => 0], 'service_tier' => 'standard'];
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6, more: ['usage' => $cached]),
        resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6, more: ['usage' => [...$cached, 'input_tokens' => 150, 'output_tokens' => 60]]),
    );

    [$reply] = $http->ask($streamed);

    expect($reply->usage->inputTokens)->toBe(250)
        ->and($reply->usage->outputTokens)->toBe(100)
        ->and($reply->usage->cacheCreationInputTokens)->toBe(14)
        ->and($reply->usage->toArray()['cache_creation'])->toBe(['ephemeral_5m_input_tokens' => 14, 'ephemeral_1h_input_tokens' => 0])
        ->and($reply->usage->toArray()['service_tier'])->toBe('standard')
        ->and(array_map(fn (array $entry): array => array_intersect_key($entry, ['type' => 1, 'model' => 1, 'input_tokens' => 1, 'output_tokens' => 1]), $reply->usage->toArray()['iterations']))->toEqual([
            ['type' => 'message', 'model' => 'claude-opus-5-6', 'input_tokens' => 100, 'output_tokens' => 40],
            ['type' => 'message', 'model' => 'claude-opus-5-6', 'input_tokens' => 150, 'output_tokens' => 60],
        ])
        ->and($reply->usage->billedTokens())->toBe(100 + 40 + 7 + 3 + 150 + 60 + 7 + 3);
})->with('modes');

test('a model\'s counts are never added to another\'s, and the iterations a response lists are kept', function (bool $streamed) {
    $usage = ['input_tokens' => 10, 'output_tokens' => 5];
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => 'One.']], 'token-1', more: ['usage' => [...$usage, 'iterations' => [
            ['type' => 'message', 'model' => 'claude-opus-5-6', 'input_tokens' => 8, 'output_tokens' => 1],
            ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 10, 'output_tokens' => 5],
        ]]]),
        resumable('end_turn', [['type' => 'text', 'text' => 'Two.']], more: ['model' => 'claude-opus-4-8', 'usage' => ['input_tokens' => 20, 'output_tokens' => 6]]),
    );

    [$reply] = $http->ask($streamed);

    expect($reply->usage->inputTokens)->toBe(20)
        ->and($reply->usage->outputTokens)->toBe(6)
        ->and(array_map(fn (array $entry): array => [$entry['type'], $entry['model'], $entry['input_tokens']], $reply->usage->toArray()['iterations']))->toBe([
            ['message', 'claude-opus-5-6', 8], ['fallback_message', 'claude-opus-4-8', 10], ['message', 'claude-opus-4-8', 20],
        ]);
})->with('modes');

test('the docs\' paused stream goes on with the docs\' resuming one', function () {
    $docs = resumptionDocsExamples();
    // composed: the docs show each stream from the cut block on, so its envelope and the block before it are made
    $start = fn (string $id): string => "event: message_start\ndata: ".json_encode(['type' => 'message_start', 'message' => ['id' => $id, 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 21, 'output_tokens' => 1]]])."\n\n";
    $first = $start('msg_01XFDUDYJgAACzvnptvVoYEL').<<<'SSE'
        event: content_block_start
        data: {"type": "content_block_start", "index": 0, "content_block": {"type": "thinking", "thinking": "", "signature": ""}}

        event: content_block_delta
        data: {"type": "content_block_delta", "index": 0, "replayed": false, "delta": {"type": "signature_delta", "signature": "EqQBCgIYAhIM"}}

        event: content_block_stop
        data: {"type": "content_block_stop", "index": 0, "incomplete": false}

        event: content_block_start
        data: {"type": "content_block_start", "index": 1, "content_block": {"type": "text", "text": ""}}


        SSE.$docs['paused stream'];
    $second = $start('msg_02').$docs['stream of the resuming request'].<<<'SSE'
        event: content_block_stop
        data: {"type": "content_block_stop", "index": 0, "incomplete": false}

        event: message_delta
        data: {"type": "message_delta", "delta": {"stop_reason": "end_turn", "stop_sequence": null, "stop_details": {"type": "end_turn"}}, "usage": {"output_tokens": 9}}

        event: message_stop
        data: {"type": "message_stop"}


        SSE;
    $stream = fn (string $body): Response => new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    $http = new ResumableClient($stream($first), $stream($second));

    [$reply, $events] = $http->ask(true);

    expect(shownBy($events))->toBe('An index speeds up')
        ->and($reply->id)->toBe('msg_01XFDUDYJgAACzvnptvVoYEL')
        ->and($reply->toArray()['content'])->toBe([['type' => 'thinking', 'thinking' => '', 'signature' => 'EqQBCgIYAhIM'], ['type' => 'text', 'text' => 'An index speeds up']])
        ->and($reply->usage->outputTokens)->toBe(32768 + 9)
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled', 'token' => 'Er0BCkYIBxgC']);
});

test('a turn that reaches the limit comes back as it stands, its cut block apart and its token on it', function (bool $streamed) {
    $http = new ResumableClient(
        resumable('max_tokens', [thought(), ['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-2', cut: 20, replayed: 6),
    );

    [$reply, $events] = $http->ask($streamed, configure: fn (Factory $factory): Factory => $factory->withAutoResume(1));

    expect($reply->stop_reason)->toBe('max_tokens')
        ->and($reply->resumptionToken())->toBe('token-2')
        ->and($reply->toArray()['content'])->toBe([thought()])
        ->and($reply->incomplete_content[0]->type)->toBe('incomplete_text')
        ->and($reply->incomplete_content[0]->text)->toBe(substr(GUIDE, 0, 20))
        ->and($http->requests)->toHaveCount(2);

    if ($streamed) {
        expect(shownBy($events))->toBe(substr(GUIDE, 0, 20));
    }
})->with('modes');

test('a turn that never resumes passes through byte for byte', function (string $stop, ?string $token) {
    $body = resumableEvents(1, resumable($stop, [['type' => 'text', 'text' => GUIDE]], $token, cut: 6));
    $answer = new Response(200, ['Content-Type' => 'text/event-stream', 'Content-Length' => (string) strlen($body)], $body);
    $request = new Request('POST', 'https://api.anthropic.com/v1/messages', [], '{"model":"m","messages":[{"role":"user","content":"Hi"}],"stream":true}');

    $response = (new AutoResume(0))->send($request, fn (): ResponseInterface => $answer, fn (): null => null);

    expect($response->getBody()->getContents())->toBe($body);
})->with([['max_tokens', null], ['max_tokens', 'token-1'], ['end_turn', null]]);

test('a cut tool call goes on where it stopped, its input as Claude wrote it', function (bool $streamed) {
    $read = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read', 'input' => ['ratio' => 1.0, 'options' => new ArrayObject]];
    $write = ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'write', 'input' => ['path' => 'notes.txt']];
    $http = new ResumableClient(
        resumable('max_tokens', [$read, $write], 'token-1', cut: 8),
        resumable('tool_use', [$write], replayed: 8),
    );

    [$reply] = $http->ask($streamed);

    // a changed block is refused: the float stays one, the empty object too
    expect($http->raw(1))->toContain('"input":{"ratio":1.0,"options":{}}')
        ->and($http->body(1)['messages'][1]['content'])->toHaveCount(1)
        ->and($reply->stop_reason)->toBe('tool_use')
        ->and(array_map(fn ($block): array => $block->input, $reply->content))->toBe([['ratio' => 1.0, 'options' => []], ['path' => 'notes.txt']]);
})->with('modes');

test('a turn paused by a server tool goes on, its container named', function (bool $streamed) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'indexes']];
    $container = ['id' => 'container_2', 'expires_at' => '2026-12-23T00:00:00Z'];
    $http = new ResumableClient(
        resumable('pause_turn', [$search], 'token-1', more: ['container' => $container]),
        resumable('end_turn', [['type' => 'text', 'text' => 'Done.']]),
    );

    [$reply] = $http->ask($streamed, ['container' => ['skills' => [['type' => 'anthropic', 'skill_id' => 'xlsx']]]]);

    expect($http->body(1)['container'])->toBe(['id' => 'container_2', 'skills' => [['type' => 'anthropic', 'skill_id' => 'xlsx']]])
        ->and($http->body(1)['messages'][1]['content'])->toBe([$search])
        // the last response names no container: the turn still ran in one
        ->and($reply->container)->toBe($container)
        ->and(array_map(fn ($block): string => $block->type, $reply->content))->toBe(['server_tool_use', 'text']);
})->with('modes');

test('a container given by its ID is the latest one on each request', function () {
    $http = new ResumableClient(
        resumable('pause_turn', [['type' => 'text', 'text' => 'One.']], 'token-1', more: ['container' => ['id' => 'container_2', 'expires_at' => '2026-12-23T00:00:00Z']]),
        resumable('end_turn', [['type' => 'text', 'text' => 'Done.']]),
    );

    $http->ask(false, ['container' => 'container_1']);

    expect($http->body(1)['container'])->toBe('container_2');
});

test('a fallback model\'s block takes the place of the one that was cut in the same response', function () {
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']];
    $events = fn (array ...$events): string => implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    $start = ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]];
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => 'One.']], 'token-1'),
        new Response(200, ['Content-Type' => 'text/event-stream'], $events(
            $start,
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'replayed' => false, 'delta' => ['type' => 'text_delta', 'text' => 'Refu']],
            ['type' => 'content_block_stop', 'index' => 0, 'incomplete' => true],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $fallback],
            ['type' => 'content_block_stop', 'index' => 0, 'incomplete' => false],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'replayed' => false, 'delta' => ['type' => 'text_delta', 'text' => 'Two.']],
            ['type' => 'content_block_stop', 'index' => 1, 'incomplete' => false],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 5]],
            ['type' => 'message_stop'],
        )),
    );

    [$reply, $seen] = $http->ask(true);

    expect($reply->toArray()['content'])->toBe([['type' => 'text', 'text' => 'One.'], $fallback, ['type' => 'text', 'text' => 'Two.']])
        ->and($reply->model)->toBe('claude-opus-4-8')
        ->and(array_values(array_filter($seen, fn (array $event): bool => ($event['incomplete'] ?? null) === true)))->toHaveCount(1);
});

test('a cut block that came whole in its start isn\'t sent until it\'s complete', function () {
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => 'One.'], ['type' => 'redacted_thinking', 'data' => 'cut']], 'token-1', cut: 0),
        resumable('end_turn', [['type' => 'redacted_thinking', 'data' => 'whole'], ['type' => 'text', 'text' => 'Two.']]),
    );

    [$reply] = $http->ask(true);

    expect($reply->toArray()['content'])->toBe([['type' => 'text', 'text' => 'One.'], ['type' => 'redacted_thinking', 'data' => 'whole'], ['type' => 'text', 'text' => 'Two.']])
        ->and($http->body(1)['messages'][1]['content'])->toBe([['type' => 'text', 'text' => 'One.']]);
});

test('a response that comes whole in its message_start is streamed', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read', 'input' => ['path' => 'a'], 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_1']];
    $start = ['type' => 'message_start', 'message' => [...resumableMessage(2, resumable('tool_use', [$call]))]];
    $http = new ResumableClient(
        resumable('pause_turn', [['type' => 'text', 'text' => 'One.']], 'token-1'),
        new Response(200, ['Content-Type' => 'text/event-stream'], "event: message_start\ndata: ".json_encode($start)."\n\nevent: message_stop\ndata: {\"type\":\"message_stop\"}\n\n"),
    );

    [$reply, $events] = $http->ask(true);

    expect($reply->stop_reason)->toBe('tool_use')
        ->and($reply->toArray()['content'])->toBe([['type' => 'text', 'text' => 'One.'], $call])
        ->and($reply->usage->inputTokens)->toBe(30)
        ->and(array_column($events, 'type'))->toBe(['message_start', 'content_block_start', 'content_block_delta', 'content_block_stop', 'message_delta', 'message_delta', 'content_block_start', 'content_block_stop', 'message_delta']);
});

test('a resuming request has the client\'s retries, and the turn never starts over', function (bool $streamed) {
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        overloadedResume(),
        lostConnection(),
        resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6),
    );

    [$reply] = $http->ask($streamed, configure: fn (Factory $factory): Factory => $factory->withAutoResume(3)->withMaxRetries(2));

    expect($reply->content[0]->text)->toBe(GUIDE)
        ->and(array_map(fn (int $index): ?string => $http->body($index)['resumption']['token'] ?? null, [0, 1, 2, 3]))->toBe([null, 'token-1', 'token-1', 'token-1']);
})->with('modes');

test('a resuming request that fails for good throws its own error, and nothing is sent again', function (bool $streamed, string $failure, string $exception) {
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        ...array_map(fn (): mixed => $failure === 'status' ? overloadedResume() : lostConnection(), [1, 2, 3]),
    );

    expect(fn () => $http->ask($streamed, configure: fn (Factory $factory): Factory => $factory->withAutoResume(3)->withMaxRetries(2)))->toThrow($exception)
        ->and($http->requests)->toHaveCount(4)
        ->and($http->body(3)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1']);
})->with('modes')->with([
    'a status' => ['status', OverloadedException::class],
    'no answer' => ['connection', ConnectionException::class],
]);

test('a stream whose resuming request failed has ended, with the usage so far reported', function () {
    $http = new ResumableClient(resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6), overloadedResume());
    $reported = new ArrayObject;
    $client = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3)->withStreamCompletionHandler(function (StreamResponse $stream) use ($reported): void {
        $reported[] = [$stream->completed(), $stream->usage()['output_tokens'], count($stream->usage()['iterations'])];
    }));
    $stream = $client->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    expect(fn () => iterator_to_array($stream, false))->toThrow(OverloadedException::class)
        ->and($reported->getArrayCopy())->toBe([[false, 5, 1]])
        // read on, it's over: the resuming request isn't sent again
        ->and(iterator_to_array($stream, false))->toBe([])
        ->and($http->requests)->toHaveCount(2);
});

test('a stream left partway has reported every request that was billed, and asks for no more', function () {
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6),
    );
    $usage = new ArrayObject;
    $client = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3)->withStreamCompletionHandler(function (StreamResponse $stream) use ($usage): void {
        $usage[] = [$stream->usage()['input_tokens'], $stream->usage()['output_tokens'], count($stream->usage()['iterations'] ?? [])];
    }));
    $ask = fn (): StreamResponse => $client->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    // left once the second response has begun: its input is billed too
    $text = '';
    $stream = $ask();

    foreach ($stream as $event) {
        $text .= $event->delta->text;

        if (strlen($text) > 6) {
            break;
        }
    }

    $stream->close();

    expect($usage->getArrayCopy())->toBe([[30, 6, 2]]);

    // left at the pause: nothing more is asked for
    $http = new ResumableClient(resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6));
    $stream = $http->client()->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    foreach ($stream as $event) {
        if ($event->type === 'message_delta') {
            break;
        }
    }

    $stream->close();

    expect($event->delta->stop_reason)->toBeNull()
        ->and($event->usage->outputTokens)->toBe(5)
        ->and($http->requests)->toHaveCount(1);
});

test('a stream that ends before its message_stop isn\'t resumed', function () {
    $whole = resumableEvents(1, resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6));
    $http = new ResumableClient(new Response(200, ['Content-Type' => 'text/event-stream'], substr($whole, 0, strpos($whole, 'event: message_stop'))));
    $stream = $http->client()->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    expect($stream->finalMessage()->incomplete_content[0]->text)->toBe('An ind')
        ->and($stream->completed())->toBeFalse()
        ->and($http->requests)->toHaveCount(1);
});

test('the check gets the paused turn before each resume, and can stop it', function (bool $streamed) {
    $http = new ResumableClient(
        resumable('max_tokens', [thought(), ['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        resumable('server_timeout', [['type' => 'text', 'text' => GUIDE]], 'token-2', cut: 20, replayed: 6),
    );
    $turns = new ArrayObject;

    [$reply] = $http->ask($streamed, ['temperature' => 1.0], fn (Factory $factory): Factory => $factory->withAutoResume(shouldResume: function (PausedTurn $turn) use ($turns): bool {
        $turns[] = $turn;

        return $turn->message->usage->billedTokens() < 20;
    }));

    expect($reply->resumptionToken())->toBe('token-2')
        ->and($http->requests)->toHaveCount(2)
        ->and($turns)->toHaveCount(2)
        ->and($turns[0]->message->stop_reason)->toBe('max_tokens')
        // the text so far, to save or show, streamed or not
        ->and($turns[0]->message->incomplete_content[0]->type)->toBe('incomplete_text')
        ->and($turns[0]->message->incomplete_content[0]->text)->toBe('An ind')
        ->and($turns[1]->message->incomplete_content[0]->text)->toBe(substr(GUIDE, 0, 20))
        ->and($turns[0]->message->meta()->requestId)->toBe('req_1')
        ->and($turns[0]->resumes)->toBe([])
        ->and($turns[1]->message->stop_reason)->toBe('server_timeout')
        ->and($turns[1]->message->usage->billedTokens())->toBe(40)
        ->and($turns[1]->message->meta()->requestId)->toBe('req_2')
        ->and($turns[1]->resumes)->toBe(['max_tokens' => 1])
        ->and($turns[1]->timesResumed())->toBe(1)
        ->and($turns[1]->streamed)->toBe($streamed);
})->with('modes');

test('the paused turn\'s parameters resume it later, as the client would have', function (bool $streamed) {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read', 'input' => ['ratio' => 1.0, 'options' => new ArrayObject]];
    $parameters = ['tools' => [['name' => 'read', 'input_schema' => ['type' => 'object', 'properties' => new ArrayObject]]]];
    $saved = new ArrayObject;
    $script = [
        resumable('max_tokens', [$call, ['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6),
    ];
    $http = new ResumableClient(...$script);
    $http->ask($streamed, $parameters);

    $stopped = new ResumableClient($script[0]);
    $stopped->ask($streamed, $parameters, fn (Factory $factory): Factory => $factory->withAutoResume(shouldResume: function (PausedTurn $turn) use ($saved): bool {
        $saved[] = json_encode($turn->parameters, JSON_PRESERVE_ZERO_FRACTION);

        return false;
    }));

    $later = new ResumableClient($script[1]);
    $later->client(fn (Factory $factory): Factory => $factory)->messages()->create(json_decode($saved[0], true));

    // `{}` comes out of plain JSON decoding as `[]`: what was saved holds it, for a caller who decodes objects
    $sent = json_decode($http->raw(1), true);
    unset($sent['stream']);

    expect($later->body(0))->toBe($sent)
        ->and($saved[0])->toContain('"input":{"ratio":1.0,"options":{}}')->toContain('"properties":{}')
        ->and($later->requests[0]->getHeaderLine('anthropic-beta'))->toBe('resumption-2026-10-08');
})->with('modes');

test('an exception from the check reaches the caller, and the turn isn\'t started over', function (bool $streamed) {
    $http = new ResumableClient(resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6));

    expect(fn () => $http->ask($streamed, configure: fn (Factory $factory): Factory => $factory->withMaxRetries(2)->withAutoResume(shouldResume: fn (): bool => throw new ConnectionException(new class('The budget store is down') extends RuntimeException implements ClientExceptionInterface {}))))
        ->toThrow(ConnectionException::class, 'The budget store is down')
        ->and($http->requests)->toHaveCount(1);
})->with('modes');

test('it leaves alone what it can\'t or mustn\'t resume', function (array $parameters, mixed $resumption, string $beta) {
    $http = new ResumableClient(resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6));

    [$reply] = $http->ask(false, $parameters);

    expect($http->body(0)['resumption'] ?? null)->toBe($resumption)
        ->and($http->requests[0]->getHeaderLine('anthropic-beta'))->toBe($beta)
        ->and($http->requests)->toHaveCount(1)
        ->and($reply->stop_reason)->toBe('max_tokens');
})->with([
    'a call that turned it off' => [['resumption' => ['type' => 'disabled']], ['type' => 'disabled'], 'resumption-2026-10-08'],
    'a thread\'s request' => [['thread' => ['type' => 'create']], null, ''],
    'a fallback credit\'s retry' => [['fallback_credit_token' => ['token' => 'fc_1', 'mode' => 'strict']], null, ''],
    // composed: a history that ends in a server tool's call was paused without a token
    'a turn paused without a token' => [['messages' => [['role' => 'user', 'content' => 'Search.'], ['role' => 'assistant', 'content' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'q']]]]]], null, 'resumption-2026-10-08'],
]);

test('a history that ends in your own tool\'s result is resumed', function () {
    $http = new ResumableClient(resumable('max_tokens', [['type' => 'text', 'text' => 'One.']], 'token-1'), resumable('end_turn', [['type' => 'text', 'text' => 'Two.']]));

    $http->ask(false, ['messages' => [['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'ok']]]], 'thread' => null]);

    expect($http->requests)->toHaveCount(2)
        ->and($http->body(1)['messages'][1])->toBe(['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'One.']]]);
});

test('token counts, batches and other endpoints pass through', function () {
    $http = new ResumableClient(
        new Response(200, ['Content-Type' => 'application/json'], '{"input_tokens":3}'),
        new Response(200, ['Content-Type' => 'application/json'], '{"data":[],"has_more":false,"first_id":null,"last_id":null}'),
    );
    $client = $http->client();

    $client->messages()->countTokens(['model' => 'claude-opus-5-6', 'messages' => [['role' => 'user', 'content' => 'Hi']]]);
    $client->models()->list();

    expect($http->body(0))->not->toHaveKey('resumption')
        ->and($http->requests[0]->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($http->requests[1]->hasHeader('anthropic-beta'))->toBeFalse();
});

test('every request goes through the middleware, with the caller\'s betas, and a raw or a per-call one is resumed too', function () {
    $script = fn (): array => [resumable('max_tokens', [['type' => 'text', 'text' => 'One.']], 'token-1'), resumable('end_turn', [['type' => 'text', 'text' => 'Two.']])];
    $http = new ResumableClient(...$script(), ...$script());
    $seen = new ArrayObject;
    $client = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3)->withMiddleware(function (RequestInterface $request, Closure $next) use ($seen): ResponseInterface {
        $seen[] = json_decode((string) $request->getBody(), true)['resumption']['token'] ?? null;

        return $next($request);
    }));
    $parameters = ['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]];

    $client->withOptions(['betas' => ['some-beta']])->messages()->create([...$parameters, 'betas' => ['resumption-2026-10-08']]);
    $raw = $client->request('POST', 'messages', $parameters);

    expect($seen->getArrayCopy())->toBe([null, 'token-1', null, 'token-1'])
        ->and($http->requests[1]->getHeaderLine('anthropic-beta'))->toBe($http->requests[0]->getHeaderLine('anthropic-beta'))
        ->and(explode(',', $http->requests[0]->getHeaderLine('anthropic-beta')))->toEqualCanonicalizing(['some-beta', 'resumption-2026-10-08'])
        ->and(array_column($raw->data['content'], 'text'))->toBe(['One.', 'Two.']);
});

test('an answer that isn\'t a message, or is an error, comes back as it is', function () {
    $http = new ResumableClient(new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'), new Response(400, [], '{"type":"error","error":{"type":"invalid_request_error","message":"Bad"}}'));
    $client = $http->client();

    expect($client->request('POST', 'messages', ['messages' => [['role' => 'user', 'content' => 'Hi']]])->data)->toBe(['ok' => true])
        ->and(fn () => $client->messages()->create(['model' => 'claude-opus-5-6', 'max_tokens' => 1, 'messages' => [['role' => 'user', 'content' => 'Hi']]]))->toThrow(ErrorException::class, 'Bad')
        ->and($http->requests)->toHaveCount(2);
});

test('it needs a limit, and can\'t be set beside the refusal fallback', function () {
    expect(fn () => Anthropic::factory()->withAutoResume())->toThrow(InvalidArgumentException::class, 'needs a limit')
        ->and(fn () => Anthropic::factory()->withAutoResume(-1))->toThrow(InvalidArgumentException::class, '0 or more')
        ->and(fn () => Anthropic::factory()->withApiKey('foo')->withMiddleware(new RefusalFallbackMiddleware(['claude-opus-4-8']))->withAutoResume(3)->make())->toThrow(InvalidArgumentException::class, 'can\'t be combined')
        ->and(fn () => Anthropic::factory()->withApiKey('foo')->withConfig(['max_resumes' => 3, 'middleware' => [new RefusalFallbackMiddleware(['claude-opus-4-8'])]])->make())->toThrow(InvalidArgumentException::class, 'can\'t be combined');
});

test('a config sets the limit, and the settings read it back', function (mixed $value, ?int $limit) {
    expect(Anthropic::factory()->withConfig(['api_key' => 'foo', 'max_resumes' => $value])->make()->settings()->maxResumes)->toBe($limit);
})->with([[3, 3], ['3', 3], [' 2 ', 2], [0, null], ['0', null], ['', null], [null, null], [false, null]]);

test('a config refuses a limit that isn\'t a whole number', function (mixed $value) {
    expect(fn () => Anthropic::factory()->withConfig(['max_resumes' => $value]))->toThrow(InvalidArgumentException::class, 'The [max_resumes] config value must be a whole number of 0 or more.');
})->with([[-1], ['many'], [1.5], [true]]);

test('a cut call reaches the check with the input so far', function (bool $streamed) {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read', 'input' => ['path' => 'notes.txt']];
    $http = new ResumableClient(resumable('max_tokens', [$call], 'token-1', cut: 8));
    $turns = new ArrayObject;

    $http->ask($streamed, configure: fn (Factory $factory): Factory => $factory->withAutoResume(shouldResume: function (PausedTurn $turn) use ($turns): bool {
        $turns[] = $turn->message;

        return false;
    }));

    expect($turns[0]->content)->toBe([])
        ->and($turns[0]->incomplete_content[0]->type)->toBe('incomplete_tool_use')
        ->and($turns[0]->incomplete_content[0]->partial_json)->toBe('{"path":')
        ->and($turns[0]->incomplete_content[0]->tool_use_id)->toBe('toolu_1');
})->with('modes');

test('an error in a resuming stream names the request that failed, after the usage before it', function () {
    $failed = resumableEvents(2, resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6));
    $error = "event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n";
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6),
        new Response(200, ['Content-Type' => 'text/event-stream', 'request-id' => 'req_second'], str_replace("event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n", $error, $failed)),
    );
    $usage = new ArrayObject;
    $stream = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3)->withStreamCompletionHandler(function (StreamResponse $stream) use ($usage): void {
        $usage[] = $stream->usage()['output_tokens'];
    }))->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    try {
        $stream->finalMessage();
        $thrown = null;
    } catch (OverloadedException $thrown) {
    }

    expect($thrown?->getRequestId())->toBe('req_second')
        ->and($usage->getArrayCopy())->toBe([10]);
});

test('what a stream held back reaches the reader before the failure that ended it', function (?string $error) {
    $events = resumableEvents(1, resumable('end_turn', [['type' => 'text', 'text' => GUIDE]]));
    $body = Utils::streamFor(str_replace("event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n", $error ?? '', $events));

    if ($error === null) {
        $body = new FnStream([
            'isSeekable' => fn (): bool => false,
            'getMetadata' => fn (): mixed => null,
            'eof' => fn (): bool => false,
            'close' => fn (): null => null,
            'read' => fn (int $length): string => $body->eof() || ($bytes = $body->read($length)) === '' ? throw new RuntimeException('Connection reset by peer') : $bytes,
        ]);
    }

    $http = new ResumableClient(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
    $usage = new ArrayObject;
    $stream = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3)->withStreamCompletionHandler(function (StreamResponse $stream) use ($usage): void {
        $usage[] = $stream->usage()['output_tokens'];
    }))->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    expect(fn () => $stream->finalMessage())->toThrow(Exception::class)
        // the final count, not message_start's
        ->and($usage->getArrayCopy())->toBe([5]);
})->with([
    'an error event' => ["event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"api_error\",\"message\":\"Internal server error\"}}\n\n"],
    'a read that fails' => [null],
]);

test('a stream can be read on after a read that failed once', function () {
    $body = Utils::streamFor(resumableEvents(1, resumable('end_turn', [['type' => 'text', 'text' => GUIDE]])));
    $reads = 0;
    $flaky = new FnStream([
        'isSeekable' => fn (): bool => false,
        'getMetadata' => fn (): mixed => null,
        'eof' => fn (): bool => $body->eof(),
        'close' => fn (): null => null,
        'read' => function (int $length) use ($body, &$reads): string {
            return ++$reads === 3 ? throw new RuntimeException('timed out') : $body->read(300);
        },
    ]);
    $stream = (new ResumableClient(new Response(200, [], $flaky)))->client()->messages()->createStreamed(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Hi']]]);

    expect(fn () => $stream->finalMessage())->toThrow(RuntimeException::class, 'timed out')
        ->and($stream->finalMessage()->content[0]->text)->toBe(GUIDE)
        ->and($stream->completed())->toBeTrue();
});

test('a stream is one because it was asked for, whatever content type a gateway gives it', function () {
    $http = new ResumableClient(
        new Response(200, [], resumableEvents(1, resumable('max_tokens', [['type' => 'text', 'text' => GUIDE]], 'token-1', cut: 6))),
        new Response(200, ['Content-Type' => 'text/plain'], resumableEvents(2, resumable('end_turn', [['type' => 'text', 'text' => GUIDE]], replayed: 6))),
    );

    [$reply, $events] = $http->ask(true);

    expect($reply->content[0]->text)->toBe(GUIDE)
        ->and(shownBy($events))->toBe(GUIDE);
});

test('a caller\'s own token is resumed, on the assistant message it came with', function (bool $streamed, mixed $given, array $before) {
    $http = new ResumableClient(
        resumable('max_tokens', [['type' => 'text', 'text' => 'Two.']], 'token-2'),
        resumable('end_turn', [['type' => 'text', 'text' => 'Three.']]),
    );

    [$reply] = $http->ask($streamed, [
        'messages' => [['role' => 'user', 'content' => 'Count.'], ['role' => 'assistant', 'content' => $given]],
        'resumption' => ['type' => 'enabled', 'token' => 'token-1'],
    ]);

    expect($http->body(0)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['messages'])->toBe([
            ['role' => 'user', 'content' => 'Count.'],
            ['role' => 'assistant', 'content' => [...$before, ['type' => 'text', 'text' => 'Two.']]],
        ])
        // the reply holds what these requests answered with, not what the caller had
        ->and(array_map(fn ($block): ?string => $block->text, $reply->content))->toBe(['Two.', 'Three.']);
})->with('modes')->with([
    'blocks' => [[['type' => 'text', 'text' => 'One.']], [['type' => 'text', 'text' => 'One.']]],
    'text' => ['One.', [['type' => 'text', 'text' => 'One.']]],
]);
