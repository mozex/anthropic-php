<?php

declare(strict_types=1);

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Factory;
use Anthropic\Resumption\PausedTurn;
use Anthropic\Threads\MessageThread;
use GuzzleHttp\Psr7\Response;

dataset('streamed', ['whole' => [false], 'streamed' => [true]]);

test('a client that resumes by itself goes on with a thread\'s turn on the thread, and the next turn continues from its last response', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), restOfGuide(), resumable('end_turn', [['type' => 'text', 'text' => 'Yes.']]));
    $thread = resumingThread($http);

    $reply = threadTurn($thread, $streamed);
    $anchor = $thread->previousMessageId();
    threadTurn($thread, $streamed, ['role' => 'user', 'content' => 'Is it done?']);

    expect($reply->toArray()['content'])->toBe([RESUMED_THINKING, RESUMED_TEXT])
        ->and($reply->stop_reason)->toBe('end_turn')
        ->and($reply->usage->outputTokens)->toBe(10)
        ->and($anchor)->toBe('msg_2')
        ->and($http->body(0)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(0)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(1))->toBe([
            'model' => 'claude-opus-5-6', 'max_tokens' => 32768,
            ...($streamed ? ['stream' => true] : []),
            'messages' => [], 'thread' => ['type' => 'continue', 'previous_message_id' => 'msg_1'], 'resumption' => ['type' => 'enabled', 'token' => 'token-1'],
        ])
        ->and($http->body(2)['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_2'])
        ->and($http->body(2)['messages'])->toBe([['role' => 'user', 'content' => 'Is it done?']])
        ->and(array_unique(array_map(fn ($request): string => $request->getHeaderLine('anthropic-beta'), $http->requests)))->toBe(['message-threads-2026-08-12,resumption-2026-10-08'])
        ->and($thread->messages())->toHaveCount(4);
})->with('streamed');

test('a thread lost while its turn is resumed goes again as a new one, with the same token and the turn\'s blocks as they came', function (bool $streamed) {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['ratio' => 1.0, 'options' => new ArrayObject]];
    $http = new ResumableClient(
        resumable('end_turn', [['type' => 'text', 'text' => 'Hello.']]),
        resumable('max_tokens', [RESUMED_THINKING, $call, RESUMED_TEXT], 'token-1', cut: 6),
        threadLost(),
        restOfGuide(),
    );
    $thread = resumingThread($http);

    threadTurn($thread, $streamed, ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi', 'cache_control' => ['type' => 'ephemeral']]]]);
    threadTurn($thread, $streamed, ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Write it.', 'cache_control' => ['type' => 'ephemeral']]]]);
    $whole = $http->body(3);

    expect($whole['thread'])->toBe(['type' => 'create'])
        ->and($whole['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($whole['system'])->toBe('You write guides.')
        ->and($whole['messages'])->toHaveCount(4)
        // an answered message goes without its cache breakpoint, the resumed turn's as it went
        ->and($whole['messages'][0]['content'][0])->not->toHaveKey('cache_control')
        ->and($whole['messages'][2]['content'][0])->toHaveKey('cache_control')
        ->and(array_column($whole['messages'][3]['content'], 'type'))->toBe(['thinking', 'tool_use'])
        ->and($http->raw(3))->toContain('"input":{"ratio":1.0,"options":{}}')->toContain('"properties":{}')
        ->and($thread->previousMessageId())->toBe('msg_4');
})->with('streamed');

test('a turn a fallback model wrote is resumed with the whole history, since a thread doesn\'t keep it', function (bool $streamed) {
    $iterations = [['type' => 'message', 'model' => 'claude-opus-5-6', 'input_tokens' => 10, 'output_tokens' => 1], ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 10, 'output_tokens' => 5]];
    $http = new ResumableClient(pausedGuide(more: ['usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'iterations' => $iterations]]), restOfGuide(), restOfGuide());
    $thread = resumingThread($http, ['fallbacks' => [['model' => 'claude-opus-4-8']]]);

    threadTurn($thread, $streamed);
    threadTurn($thread, $streamed);

    expect($http->body(1)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]])
        ->and($http->body(1)['fallbacks'])->toBe([['model' => 'claude-opus-4-8']])
        ->and($http->body(2)['thread'])->toBe(['type' => 'create']);
})->with('streamed');

test('a thread that goes on without one resumes with the whole history', function (bool $streamed) {
    $http = new ResumableClient(threadLost('thread_unsupported_request', 400), pausedGuide(), restOfGuide());
    $thread = resumingThread($http, continueUnthreaded: true);
    $reply = threadTurn($thread, $streamed);

    expect($reply->stop_reason)->toBe('end_turn')
        ->and($http->body(2))->not->toHaveKey('thread')
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]])
        ->and($http->body(2)['resumption']['token'])->toBe('token-1');
})->with('streamed');

test('the check gets a request that resumes the turn without the thread, which outlives it', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), restOfGuide());
    $paused = null;
    $check = function (PausedTurn $turn) use (&$paused): bool {
        $paused = $turn->parameters;

        return true;
    };
    $thread = $http->client(fn (Factory $factory): Factory => $factory->withAutoResume(3, $check))->messages()->thread(resumableFields([]));
    threadTurn($thread, $streamed);

    expect($paused)->not->toHaveKey('thread')
        ->and($paused['system'])->toBe('You write guides.')
        ->and($paused['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]])
        ->and($paused['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['messages'])->toBe([]);
})->with('streamed');

test('a paused thread goes on by hand, with its turn\'s own fields and its latest container', function (bool $streamed, Closure $between) {
    $container = ['id' => 'container_2', 'expires_at' => '2026-12-24T00:00:00Z'];
    $http = new ResumableClient(pausedGuide(more: ['container' => $container]), restOfGuide(), restOfGuide());
    $thread = pausableThread($http, ['container' => 'container_1', 'metadata' => ['user_id' => 'a']]);

    $reply = threadTurn($thread, $streamed, parameters: ['temperature' => 0.5, 'metadata' => null]);
    expect($reply->resumptionToken())->toBe('token-1')->and($thread->isPaused())->toBeTrue();

    $thread = $between($thread, $http);
    $rest = threadTurn($thread, $streamed, null);
    $next = threadTurn($thread, $streamed);

    expect($http->body(1)['messages'])->toBe([])
        ->and($http->body(1)['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_1'])
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['temperature'])->toBe(0.5)
        ->and($http->body(1)['container'])->toBe('container_2')
        ->and($http->body(1))->not->toHaveKeys(['metadata', 'system', 'tools'])
        ->and($rest->content[0]->text)->toBe('An index speeds up reads.')
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(2))->not->toHaveKey('temperature')
        ->and($http->body(2)['metadata'])->toBe(['user_id' => 'a'])
        ->and($thread->isPaused())->toBeFalse();
})->with('streamed')->with([
    'at once' => [fn (MessageThread $thread): MessageThread => $thread],
    'from its state as JSON' => [fn (MessageThread $thread, ResumableClient $http): MessageThread => pausableThread($http)->restore(json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION))],
]);

test('a paused thread the API lost goes on by hand with the whole history, its replies on one message', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), resumable('max_tokens', [RESUMED_TEXT, ['type' => 'text', 'text' => 'It costs writes.']], 'token-2', cut: 3, replayed: 6), threadLost(), resumable('end_turn', [['type' => 'text', 'text' => 'It costs writes.']]));
    $thread = pausableThread($http);

    threadTurn($thread, $streamed);
    threadTurn($thread, $streamed, null);
    threadTurn($thread, $streamed, null);

    expect($http->body(3)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(3)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING, RESUMED_TEXT]]])
        ->and($http->body(3)['resumption']['token'])->toBe('token-2')
        ->and($thread->messages())->toHaveCount(4);
})->with('streamed');

test('fields updated since the pause take the place of the turn\'s own, and an MCP token stays out of the state', function () {
    $server = ['type' => 'url', 'url' => 'https://mcp.example.com', 'name' => 'crm', 'authorization_token' => 'token-of-mcp'];
    $http = new ResumableClient(pausedGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK, ['max_tokens' => 40000, 'service_tier' => 'auto', 'mcp_servers' => [$server]]);
    $thread->update(['max_tokens' => 50000]);

    $state = json_encode($thread->toArray());
    pausableThread($http)->restore($state)->send();

    expect($http->body(1)['max_tokens'])->toBe(50000)
        ->and($http->body(1)['service_tier'])->toBe('auto')
        ->and($http->body(1)['mcp_servers'][0]['name'])->toBe('crm')
        ->and($state)->not->toContain('token-of-mcp');
});

test('a message to a turn cut short ends it there: every call answered, the server\'s unfinished ones out, and the cut text where Claude sees it', function (array $reply, array $assistant, ?string $threadType, array $message = ['role' => 'user', 'content' => 'Go on.'], array $answers = []) {
    $http = new ResumableClient($reply, restOfGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $thread->send($message);
    $thread->stopThreading();
    $thread->send(['role' => 'user', 'content' => 'And?']);

    expect($http->body(1)['thread']['type'])->toBe($threadType)
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled'])
        // the whole history has the same turn, whenever it goes
        ->and($http->body(2)['messages'][1] ?? null)->toBe($assistant)
        ->and($http->body(1)['messages'])->toBe([...($threadType === 'continue' ? [] : [RESUMED_ASK, $assistant]), ...$answers, $message]);
})->with([
    'text, with a token' => [pausedGuide(), ['role' => 'assistant', 'content' => [RESUMED_THINKING, ['type' => 'text', 'text' => 'An ind']]], 'create'],
    'text, without one, nothing whole' => [resumable('max_tokens', [RESUMED_TEXT], cut: 6), ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'An ind']]], 'create'],
    'text, at the server timeout' => [resumable('server_timeout', [RESUMED_TEXT], 'token-1', cut: 6), ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'An ind']]], 'create'],
    'thinking, nothing whole' => [resumable('max_tokens', [RESUMED_THINKING], cut: 3), ['role' => 'assistant', 'content' => []], 'continue'],
    'whole blocks alone' => [resumable('max_tokens', [RESUMED_TEXT], 'token-1'), ['role' => 'assistant', 'content' => [RESUMED_TEXT]], 'continue'],
    'after a call and what announced it' => [
        resumable('max_tokens', [RESUMED_TEXT, ['type' => 'connector_text', 'text' => 'Publishing.'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]], RESUMED_THINKING], 'token-1', cut: 2),
        ['role' => 'assistant', 'content' => [RESUMED_TEXT, ['type' => 'connector_text', 'text' => 'Publishing.'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]]]], 'continue',
        ['role' => 'user', 'content' => 'Go on.'],
        [['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'Not run: the reply was cut short before its tool calls could run.', 'is_error' => true]]]],
    ],
    'after a connector text whose call was cut' => [
        resumable('max_tokens', [RESUMED_TEXT, ['type' => 'connector_text', 'text' => 'Publishing.'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]]], 'token-1', cut: 2),
        ['role' => 'assistant', 'content' => [RESUMED_TEXT]], 'create',
    ],
    'after a call the message answers' => [
        resumable('max_tokens', [['type' => 'connector_text', 'text' => 'Publishing.'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]], RESUMED_THINKING], 'token-1', cut: 2),
        ['role' => 'assistant', 'content' => [['type' => 'connector_text', 'text' => 'Publishing.'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]]]], 'continue',
        ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'ok']]],
    ],
    'a server tool still running' => [
        resumable('pause_turn', [RESUMED_TEXT, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'a']]], 'token-1'),
        ['role' => 'assistant', 'content' => [RESUMED_TEXT]], 'create',
    ],
]);

test('a refusal takes back the turn it was to go on with, its message too, and leaves what was appended', function (bool $streamed, bool $byHand) {
    $refusal = resumable('refusal', []);
    $http = $byHand ? new ResumableClient(pausedGuide(), $refusal, restOfGuide()) : new ResumableClient(pausedGuide(), $refusal, restOfGuide());
    $thread = $byHand ? pausableThread($http) : resumingThread($http);
    $thread->append(['role' => 'user', 'content' => 'Here is the outline.']);
    $reply = threadTurn($thread, $streamed);
    $reply = $byHand ? threadTurn($thread, $streamed, null) : $reply;

    expect($reply->stop_reason)->toBe('refusal')
        ->and($thread->messages())->toBe([['role' => 'user', 'content' => 'Here is the outline.']])
        ->and($thread->isPaused())->toBeFalse()
        ->and($thread->previousMessageId())->toBeNull();
})->with('streamed')->with(['by itself' => [false], 'by hand' => [true]]);

test('a resumed reply that never matched its schema leaves the turn paused, to be resumed again', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), resumable('schema_enforcement_failed', []), restOfGuide());
    $thread = pausableThread($http);
    threadTurn($thread, $streamed);
    threadTurn($thread, $streamed, null);

    expect($thread->isPaused())->toBeTrue();
    threadTurn($thread, $streamed, null);

    expect($http->body(2)['resumption']['token'])->toBe('token-1')
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]]);
})->with('streamed');

test('a turn whose resuming request fails leaves the thread as it was before the call', function () {
    $http = new ResumableClient(resumable('end_turn', [RESUMED_TEXT]), pausedGuide(), overloaded(), restOfGuide());
    $thread = resumingThread($http);
    $thread->send(RESUMED_ASK);
    $before = $thread->messages();

    expect(fn () => $thread->send(['role' => 'user', 'content' => 'Another.']))->toThrow(OverloadedException::class)
        ->and($thread->messages())->toBe($before)
        // the API has the turn's first part on the thread, which the thread hasn't
        ->and($thread->previousMessageId())->toBeNull();
});

test('a paused turn whose resuming request fails can be resumed again, from the same place', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), overloaded(), restOfGuide());
    $thread = pausableThread($http);
    threadTurn($thread, $streamed);

    expect(fn () => threadTurn($thread, $streamed, null))->toThrow(OverloadedException::class)
        ->and($thread->isPaused())->toBeTrue();
    threadTurn($thread, $streamed, null);

    expect($http->body(2))->toBe($http->body(1));
})->with('streamed');

test('a dropped stream that was resuming a turn leaves it paused, and what it brought until a message comes', function (int $characters, int $kept, string $text) {
    $http = new ResumableClient(pausedGuide(), restOfGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->sendStream(RESUMED_ASK)->finalMessage();
    $stream = $thread->sendStream();
    $read = '';

    foreach ($stream->text() as $piece) {
        $read .= $piece;

        if (strlen($read) >= $characters) {
            break;
        }
    }

    $stream->close();
    expect($thread->isPaused())->toBeTrue()->and($thread->messages())->toHaveCount($kept);

    $fork = $thread->fork();
    $thread->send();
    expect($http->body(2)['resumption']['token'])->toBe('token-1')
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]]);

    $blocks = array_merge(...array_map(fn (array $message): array => $message['role'] === 'assistant' ? $message['content'] : [], $fork->parameters()['messages']));
    expect(end($blocks))->toBe(['type' => 'text', 'text' => $text]);
})->with([
    'before anything new' => [6, 2, 'An ind'],
    'partway' => [12, 3, 'An index speed'],
]);

test('a stream whose resuming request fails keeps what arrived, and the next turn sends it in a new thread', function () {
    $http = new ResumableClient(pausedGuide(), overloaded(), restOfGuide());
    $thread = resumingThread($http);

    expect(fn () => $thread->sendStream(RESUMED_ASK)->finalMessage())->toThrow(ErrorException::class);
    $thread->send(['role' => 'user', 'content' => 'Go on.']);

    expect($http->body(2)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(2)['messages'][1])->toBe(['role' => 'assistant', 'content' => [RESUMED_THINKING, ['type' => 'text', 'text' => 'An ind']]]);
});

test('a turn paused with no token goes on with resumption off, in a new thread', function (bool $streamed) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'a']];
    $http = new ResumableClient(resumable('pause_turn', [$search]), restOfGuide(), restOfGuide());
    $thread = resumingThread($http);
    threadTurn($thread, $streamed);
    threadTurn($thread, $streamed, null);
    threadTurn($thread, $streamed);

    expect($http->body(1)['resumption'])->toBe(['type' => 'disabled'])
        ->and($http->body(1)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [$search]]])
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(2)['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_2']);
})->with('streamed');

test('a thread keeps the betas it was created with: resumption turned on starts a new one, and turned off keeps the beta', function () {
    $http = new ResumableClient(...array_fill(0, 4, resumable('end_turn', [RESUMED_TEXT])));
    $plain = $http->client(fn (Factory $factory): Factory => $factory)->messages();
    $thread = $plain->thread(resumableFields([]));
    $thread->send(RESUMED_ASK);
    $state = json_encode($thread->toArray());

    // a state from before the package knew of the beta
    expect($state)->not->toContain('resum');
    $resuming = resumingThread($http)->restore($state);
    $resuming->send(RESUMED_ASK);
    $resuming->send(RESUMED_ASK);
    $plain->thread()->restore(json_encode($resuming->toArray()))->send(RESUMED_ASK);

    expect(array_map(fn (int $index): string => $http->body($index)['thread']['type'], [0, 1, 2, 3]))->toBe(['create', 'create', 'continue', 'continue'])
        ->and(array_map(fn ($request): string => $request->getHeaderLine('anthropic-beta'), $http->requests))->toBe(['message-threads-2026-08-12', ...array_fill(0, 3, 'message-threads-2026-08-12,resumption-2026-10-08')])
        ->and($http->body(3))->not->toHaveKey('resumption');
});

test('a turn that is resumed keeps the fields it started with, whatever is updated or appended meanwhile', function () {
    $http = new ResumableClient(pausedGuide(), restOfGuide(), restOfGuide());
    $thread = resumingThread($http);
    $stream = $thread->sendStream(RESUMED_ASK);

    foreach ($stream->text() as $piece) {
        $thread->update(['service_tier' => 'auto']);
        $thread->append(['role' => 'user', 'content' => 'Thanks.']);
        break;
    }

    $stream->finalMessage();
    $thread->send();

    expect($http->body(1))->not->toHaveKey('service_tier')
        ->and($http->body(2)['service_tier'])->toBe('auto')
        ->and($http->body(2)['messages'])->toBe([['role' => 'user', 'content' => 'Thanks.']]);
});

test('a token given among the fields resumes the turn it is for, and no other', function () {
    $http = new ResumableClient(overloaded(), restOfGuide(), restOfGuide());
    $thread = pausableThread($http, ['resumption' => ['type' => 'enabled', 'token' => 'token-1'], 'messages' => [RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]]]);

    expect(fn () => $thread->send())->toThrow(OverloadedException::class);
    $thread->send();
    $thread->send(RESUMED_ASK);

    expect($http->body(1)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]])
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled']);
});

test('a request made inside a thread\'s turn is not taken for it', function (bool $threading) {
    $http = new ResumableClient(pausedGuide(), resumable('max_tokens', [RESUMED_TEXT], 'token-9', cut: 6), restOfGuide());
    $messages = null;
    $client = $http->client(function (Factory $factory) use (&$messages): Factory {
        return $factory->withAutoResume(1, function (PausedTurn $turn) use (&$messages): bool {
            // a thread's request of the caller's own, which only the caller can resume
            if (($turn->parameters['system'] ?? null) === 'You write guides.') {
                $messages->create(['model' => 'claude-opus-5-6', 'max_tokens' => 10, 'messages' => [RESUMED_ASK], 'thread' => ['type' => 'create'], 'betas' => ['message-threads-2026-08-12']]);
            }

            return true;
        });
    });
    $messages = $client->messages();
    $thread = $messages->thread(resumableFields([]));
    $threading || $thread->stopThreading();
    $reply = $thread->send(RESUMED_ASK);

    expect($reply->stop_reason)->toBe('end_turn')
        ->and($http->body(1))->not->toHaveKey('resumption')
        ->and($http->body(2)['resumption']['token'])->toBe('token-1');
})->with(['threaded' => [true], 'gone on without one' => [false]]);

test('a compaction asked of a paused turn takes no token, and ends the turn where it was cut', function () {
    $http = new ResumableClient(pausedGuide(), resumable('compaction', [['type' => 'compaction', 'content' => 'A guide.']]));
    $thread = pausableThread($http);
    $thread->stopThreading();
    $thread->send(RESUMED_ASK);
    $thread->send(null, ['compaction' => ['type' => 'summarize']]);

    expect($http->body(1)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING, ['type' => 'text', 'text' => 'An ind']]]]);
});

test('a turn cut with no token starts again without a message, or resumes from its last pause', function (bool $streamed) {
    $cut = resumable('max_tokens', [RESUMED_THINKING, RESUMED_TEXT], cut: 6);
    $http = new ResumableClient($cut, pausedGuide(), $cut, restOfGuide());
    $thread = pausableThread($http);

    foreach ([RESUMED_ASK, null, null, null] as $message) {
        threadTurn($thread, $streamed, $message);
    }

    expect($http->body(1)['messages'])->toBe([RESUMED_ASK])
        ->and($http->body(1)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(2)['resumption']['token'])->toBe('token-1')
        // the docs' "Retry": an earlier resuming request again, the later responses left out
        ->and($http->body(3)['resumption']['token'])->toBe('token-1')
        ->and($http->body(3)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]])
        ->and($thread->messages())->toHaveCount(3);
})->with('streamed');

test('a turn that failed or was refused leaves the calls of a cut one to be answered again', function (array|Response $reply) {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $http = new ResumableClient(resumable('max_tokens', [$call, RESUMED_TEXT], 'token-1', cut: 6), $reply, restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);

    try {
        $thread->send(['role' => 'user', 'content' => 'Go on.']);
    } catch (OverloadedException) {
        // the message is taken back
    }

    expect($thread->isPaused())->toBeTrue()->and($thread->messages())->toHaveCount(2);
    $thread->send();
    expect($http->body(2)['resumption']['token'])->toBe('token-1');
})->with(['failed' => [fn () => overloaded()], 'refused' => [fn () => resumable('refusal', [])]]);

test('a refused resume leaves the turn before it alone, one that was cut on a call too', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $http = new ResumableClient(resumable('max_tokens', [$call, RESUMED_TEXT], 'token-1', cut: 6), pausedGuide('token-2'), resumable('refusal', []));
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $thread->send(['role' => 'user', 'content' => 'Go on.']);
    $thread->send();
    // what the Laravel package does after it
    $thread->takeBackRefused(resumed: true);

    expect($thread->messages())->toHaveCount(2)->and($thread->isPaused())->toBeTrue();
});

test('a refused model\'s part goes back as it came while requests have the resumption beta', function () {
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']];
    $blocks = [RESUMED_THINKING, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]], $fallback, RESUMED_TEXT];
    $http = new ResumableClient(resumable('end_turn', $blocks), restOfGuide());
    $thread = pausableThread($http);
    $thread->stopThreading();
    $thread->send(RESUMED_ASK);
    $thread->send(['role' => 'user', 'content' => 'Go on.']);

    expect($http->body(1)['messages'][1]['content'])->toBe($blocks);
});

test('setMessages() to a history that ends at a paused reply keeps it paused', function () {
    $http = new ResumableClient(pausedGuide('token-1'), pausedGuide('token-2'), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $history = $thread->messages();
    $thread->send();
    $thread->setMessages($history);
    $thread->send();

    expect($http->body(2)['resumption']['token'])->toBe('token-1')
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]]);
});

test('parameters() end a paused turn where a message can follow', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $http = new ResumableClient(resumable('max_tokens', [$call, RESUMED_TEXT], 'token-1', cut: 6));
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);

    expect($thread->parameters()['messages'])->toBe([
        RESUMED_ASK,
        ['role' => 'assistant', 'content' => [$call, ['type' => 'text', 'text' => 'An ind']]],
        ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'Not run: the reply was cut short before its tool calls could run.', 'is_error' => true]]],
    ])->and($thread->messages())->toHaveCount(2);
});

test('a call\'s resumption wins only with a token or another type of its own', function (array $given, array $sent) {
    $http = new ResumableClient(pausedGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $thread->send(null, ['resumption' => $given]);

    expect($http->body(1)['resumption'])->toBe($sent);
})->with([
    'enabled, as the first call had it' => [['type' => 'enabled'], ['type' => 'enabled', 'token' => 'token-1']],
    'a token' => [['type' => 'enabled', 'token' => 'token-0'], ['type' => 'enabled', 'token' => 'token-0']],
    'off' => [['type' => 'disabled'], ['type' => 'disabled']],
]);

test('fields given to the turn that creates a resumed thread stay the thread\'s', function (bool $streamed) {
    $http = new ResumableClient(pausedGuide(), restOfGuide(), restOfGuide());
    $thread = resumingThread($http);
    threadTurn($thread, $streamed, parameters: ['system' => 'You write books.']);
    threadTurn($thread, $streamed);

    expect($thread->parameters()['system'])->toBe('You write books.')
        ->and($http->body(2)['thread']['type'])->toBe('continue');
})->with('streamed');

test('a thread lost over and over goes without one, whatever token its turns hold', function () {
    $http = new ResumableClient(pausedGuide('token-1'), threadLost(), pausedGuide('token-2'), threadLost(), restOfGuide());
    $thread = pausableThread($http, continueUnthreaded: true);
    $thread->send(RESUMED_ASK);
    $thread->send();
    $thread->send();

    expect($thread->isThreading())->toBeFalse()
        ->and($http->body(4))->not->toHaveKey('thread')
        ->and($http->body(4)['resumption']['token'])->toBe('token-2');
});

test('a resuming request keeps the numbers of the first one as they went out', function () {
    $http = new ResumableClient(pausedGuide(), threadLost(), restOfGuide());
    $thread = resumingThread($http, ['tools' => [['name' => 'publish', 'input_schema' => ['type' => 'object', 'properties' => ['price' => ['type' => 'number', 'minimum' => 1.0]]]]]]);
    $thread->send(RESUMED_ASK);

    expect($http->raw(0))->toContain('"minimum":1}')->and($http->raw(2))->toContain('"minimum":1}');
});

test('setMessages() keeps the replies a changed history still starts with, so a cut turn goes on as one', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $http = new ResumableClient(resumable('max_tokens', [$call, RESUMED_TEXT], cut: 6), restOfGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $history = $thread->messages();
    $thread->send(['role' => 'user', 'content' => 'Go on.']);
    $thread->setMessages([...$history, ['role' => 'user', 'content' => 'Something else.']]);
    $thread->send();
    $messages = $http->body(2)['messages'];

    expect($messages)->toHaveCount(4)
        ->and($messages[1]['content'])->toBe([$call, ['type' => 'text', 'text' => 'An ind']])
        ->and($messages[2]['content'][0]['tool_use_id'])->toBe('toolu_1')
        ->and($messages[3]['content'])->toBe('Something else.');
});

test('a compaction after a reply cut with no token has the reply in it', function () {
    $http = new ResumableClient(resumable('max_tokens', [RESUMED_THINKING, RESUMED_TEXT], cut: 6), resumable('compaction', [['type' => 'compaction', 'content' => 'A guide.']]));
    $thread = pausableThread($http);
    $thread->stopThreading();
    $thread->send(RESUMED_ASK);
    $thread->send(null, ['compaction' => ['type' => 'summarize']]);

    expect($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING, ['type' => 'text', 'text' => 'An ind']]]]);
});

test('a turn paused again after going on with resumption off goes on with it off still', function (bool $threading, bool $later) {
    $search = fn (string $id): array => ['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_search', 'input' => ['query' => 'a']];
    $plain = ['stop' => 'pause_turn', 'details' => null, 'cut' => null, 'replayed' => 0, 'more' => []];
    $http = new ResumableClient(resumable('pause_turn', [$search('srvtoolu_1')]), ['blocks' => [$search('srvtoolu_2')]] + $plain, restOfGuide(), restOfGuide());
    $thread = pausableThread($http, $later ? ['resumption' => null] : []);
    $threading || $thread->stopThreading();
    $thread->send(RESUMED_ASK);
    $thread->update(['resumption' => ['type' => 'enabled']]);
    $thread->send();
    $thread->send();
    $thread->send(RESUMED_ASK);

    expect(array_map(fn (int $index): ?string => $http->body($index)['resumption']['type'] ?? null, [1, 2, 3]))->toBe(['disabled', 'disabled', 'enabled']);
})->with(['threaded' => [true], 'without a thread' => [false]])->with(['on from the start' => [false], 'turned on later' => [true]]);

test('a paused turn sent with resumption off goes whole, since the thread takes only its token', function () {
    $http = new ResumableClient(pausedGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $thread->send(null, ['resumption' => ['type' => 'disabled']]);

    expect($http->body(1)['thread'])->toBe(['type' => 'create'])
        ->and($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]]);
});

test('a reply that came without resumption still goes back without what a refused model left, once it is on', function () {
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']];
    $plain = ['stop' => 'end_turn', 'details' => null, 'cut' => null, 'replayed' => 0, 'more' => []];
    $http = new ResumableClient(['blocks' => [RESUMED_THINKING, ['type' => 'text', 'text' => ''], $fallback, RESUMED_TEXT]] + $plain, restOfGuide());
    $thread = pausableThread($http, ['resumption' => null]);
    $thread->send(RESUMED_ASK);
    $thread->update(['resumption' => ['type' => 'enabled']]);
    $thread->send(['role' => 'user', 'content' => 'Go on.']);

    expect($http->body(1)['messages'][1]['content'])->toBe([$fallback, RESUMED_TEXT]);
});

test('parameters() answer a cut turn\'s calls ahead of a staged message too', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $thread = pausableThread(new ResumableClient(resumable('max_tokens', [$call, RESUMED_TEXT], 'token-1', cut: 6)));
    $thread->send(RESUMED_ASK);
    $thread->append(['role' => 'user', 'content' => 'Go on.']);

    expect($thread->parameters()['messages'][2]['content'][0]['tool_use_id'])->toBe('toolu_1')
        ->and($thread->parameters()['messages'][3]['content'])->toBe('Go on.');
});

test('without resumption, a cut reply that ends in a connector text continues its thread as before', function () {
    $plain = ['stop' => 'max_tokens', 'details' => null, 'cut' => null, 'replayed' => 0, 'more' => []];
    $http = new ResumableClient(['blocks' => [RESUMED_TEXT, ['type' => 'connector_text', 'text' => 'Next.']]] + $plain, restOfGuide());
    $thread = pausableThread($http, ['resumption' => null]);
    $thread->send(RESUMED_ASK);
    $thread->send(['role' => 'user', 'content' => 'Go on.']);

    expect($http->body(1)['thread']['type'])->toBe('continue');
});

test('a refused resume after a dropped one takes the whole turn back, and a cut turn refused again goes too', function (Closure $script, bool $drops) {
    $http = new ResumableClient(...$script());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);

    if ($drops) {
        $stream = $thread->sendStream();
        iterator_to_array($stream, false);
    }

    // as a stored conversation's run goes: back to a copy made before it, then what was refused off
    $before = $thread->fork();
    $thread->send();
    $thread->rewindTo($before);
    $thread->takeBackRefused(resumed: true);

    expect($thread->messages())->toBe([]);
})->with([
    'a dropped resume' => [fn (): array => [pausedGuide(), new Response(200, ['Content-Type' => 'text/event-stream'], explode('event: message_delta', resumableEvents(2, restOfGuide()))[0]), resumable('refusal', [])], true],
    'cut with no token' => [fn (): array => [resumable('max_tokens', [RESUMED_TEXT], cut: 6), resumable('refusal', [])], false],
]);

test('an update after a message ended a paused turn leaves that turn its fields, for a fork back to it', function () {
    $http = new ResumableClient(pausedGuide(), restOfGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK, ['temperature' => 0.5]);
    $thread->append(['role' => 'user', 'content' => 'Go on.']);
    $thread->update(['temperature' => 0.9]);
    $thread->send();
    $thread->fork(2)->send();

    expect($http->body(2)['resumption']['token'])->toBe('token-1')
        ->and($http->body(2)['temperature'])->toBe(0.5);
});

test('a thread lost for a turn, then as that turn is resumed, goes without one, the kept betas no change', function () {
    $http = new ResumableClient(resumable('end_turn', [RESUMED_TEXT]), threadLost(), pausedGuide(), threadLost(), restOfGuide());
    $thread = pausableThread($http, ['betas' => ['files-api-2025-04-14']], continueUnthreaded: true);
    $thread->send(RESUMED_ASK);
    $thread->send(RESUMED_ASK);
    $thread->send();

    expect($thread->isThreading())->toBeFalse();
});

test('a refused compaction leaves a turn that stopped before it, for a stored conversation too', function (?string $token) {
    $http = new ResumableClient(resumable('max_tokens', [RESUMED_TEXT], $token, cut: 6), resumable('refusal', []));
    $thread = pausableThread($http);
    $thread->stopThreading();
    $thread->send(RESUMED_ASK);
    $thread->send(null, ['compaction' => ['type' => 'summarize']]);
    $thread->takeBackRefused(resumed: true);

    expect($thread->messages())->toHaveCount(2)->and($thread->isPaused())->toBe($token !== null);
})->with(['paused' => ['token-1'], 'cut with no token' => [null]]);

test('a pause with no token whose going on was dropped is taken back with what it brought', function () {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'a']];
    $dropped = new Response(200, ['Content-Type' => 'text/event-stream'], explode('event: message_delta', resumableEvents(2, restOfGuide()))[0]);
    $thread = pausableThread(new ResumableClient(resumable('pause_turn', [$search]), $dropped));
    $thread->send(RESUMED_ASK);
    iterator_to_array($thread->sendStream(), false);
    expect($thread->messages())->toHaveCount(3);
    // a history a conversation started with stays whole
    $thread->takeBackRefused(resumed: true, started: 3);
    expect($thread->messages())->toHaveCount(3);
    $thread->takeBackRefused(resumed: true);

    expect($thread->messages())->toBe([RESUMED_ASK]);
});

test('the text a reply was cut in isn\'t added before an assistant message that takes its place', function () {
    $http = new ResumableClient(pausedGuide(), restOfGuide());
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $edited = ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'An index speeds up most reads.']]];
    $thread->setMessages([...$thread->messages(), $edited, ['role' => 'user', 'content' => 'Go on.']]);
    $thread->send();

    expect(array_slice($http->body(1)['messages'], 1, 2))->toBe([['role' => 'assistant', 'content' => [RESUMED_THINKING]], $edited]);
});

test('a fork back to a pause leaves out what ran in the part after it', function () {
    $call = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'publish', 'input' => ['a' => 1]];
    $http = new ResumableClient(resumable('max_tokens', [$call], 'token-1', cut: 4), resumable('max_tokens', [$call, RESUMED_TEXT], 'token-2', cut: 6, replayed: 4));
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    $thread->send();
    $thread->keepRan(['toolu_1' => ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'done']], []);
    $history = $thread->messages();
    $fork = $thread->fork(2);

    expect($thread->toArray()['ran'])->toHaveKey('toolu_1')
        ->and($fork->ran())->toBe([]);
    $thread->setMessages(array_slice($history, 0, 2));
    expect($thread->ran())->toBe([]);
});

test('betas given as text are the same thread lost again', function () {
    $http = new ResumableClient(resumable('end_turn', [RESUMED_TEXT]), threadLost(), pausedGuide(), threadLost(), restOfGuide());
    $thread = pausableThread($http, ['betas' => 'files-api-2025-04-14'], continueUnthreaded: true);
    $thread->send(RESUMED_ASK);
    $thread->send(RESUMED_ASK);
    $thread->send();

    expect($thread->isThreading())->toBeFalse();
});
