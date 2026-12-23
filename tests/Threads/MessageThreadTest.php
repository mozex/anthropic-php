<?php

declare(strict_types=1);

use Anthropic\Exceptions\BadRequestException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Tool;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;

test('the first turn creates the thread and the next continues it with only its new messages', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF', 'Hello again!')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $reply = $thread->send(['role' => 'user', 'content' => 'And again']);
    [$first, $second] = sentTurns($fake);

    expect($first)->toBe([
        'model' => 'claude-haiku-4-5',
        'max_tokens' => 1024,
        'system' => 'Answer in one short sentence.',
        'messages' => [['role' => 'user', 'content' => 'Hello']],
        'thread' => ['type' => 'create'],
        'betas' => ['message-threads-2026-08-12'],
    ])->and($second)->toBe([
        'model' => 'claude-haiku-4-5',
        'max_tokens' => 1024,
        'messages' => [['role' => 'user', 'content' => 'And again']],
        'thread' => ['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'],
        'betas' => ['message-threads-2026-08-12'],
    ])->and($reply->id)->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF')
        ->and($thread->previousMessageId())->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF')
        ->and($thread->lastMessage()?->id)->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF')
        ->and($thread->messages())->toBe([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello!']]],
            ['role' => 'user', 'content' => 'And again'],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello again!']]],
        ]);
});

test('appended messages go with the next turn, and the caller betas keep the threads beta once', function () {
    $fake = new ClientFake([threadReply()]);
    $thread = threadOn($fake, ['betas' => ['message-threads-2026-08-12', 'files-api-2025-04-14']]);

    $thread->append(['role' => 'user', 'content' => 'Hello'], [['role' => 'assistant', 'content' => 'Hi'], ['role' => 'user', 'content' => 'And again']]);
    $thread->send();

    expect(sentTurns($fake)[0]['messages'])->toHaveCount(3)
        ->and(sentTurns($fake)[0]['betas'])->toBe(['message-threads-2026-08-12', 'files-api-2025-04-14']);
});

test('a continue the API rejects goes again as a create with the whole history', function (Closure $error) {
    $fake = new ClientFake([threadReply(), $error(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    $replay = sentTurns($fake)[2];

    expect($replay['thread'])->toBe(['type' => 'create'])
        ->and($replay['system'])->toBe('Answer in one short sentence.')
        ->and($replay['messages'])->toHaveCount(3)
        ->and($thread->previousMessageId())->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF');
})->with([
    'already continued' => [fn () => alreadyContinued()],
    'not found' => [fn () => threadNotFound()],
    'in flight' => [fn () => BadRequestException::fake(['details' => ['error_code' => 'thread_continue_in_flight']])],
]);

test('a thread lost twice in a row goes on without one, when asked to', function () {
    $fake = new ClientFake([threadReply(), threadNotFound(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), threadNotFound(), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake, continueUnthreaded: true);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    $last = sentTurns($fake)[4];

    expect($last)->not->toHaveKey('thread')
        ->and($last)->not->toHaveKey('betas')
        ->and($last['messages'])->toHaveCount(5)
        ->and($thread->isThreading())->toBeFalse();
});

test('a thread lost twice goes on threaded when the request changed between the two, and only then', function (Closure $change, bool $threads) {
    // the reply's container goes on later turns, which explains nothing
    $replay = threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF', overrides: ['container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]);
    $fake = new ClientFake([threadReply(), threadNotFound(), $replay, threadNotFound(), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake, ['mcp_servers' => [['type' => 'url', 'url' => 'https://mcp.example.com', 'name' => 'crm', 'authorization_token' => 'token-1']]], continueUnthreaded: true);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    // the state holds the fingerprint, and never what it was made of
    $state = json_encode($thread->toArray());
    $restored = threadOn($fake, continueUnthreaded: true)->restore($state);
    $change($restored);
    $restored->send(['role' => 'user', 'content' => 'And again']);

    expect($restored->isThreading())->toBe($threads)
        ->and($state)->toMatch('/"replayed_with":"[0-9a-f]{64}"/')->not->toContain('token-1');
})->with([
    'nothing changed' => [fn () => null, false],
    'a limit, which changes from turn to turn' => [fn ($thread) => $thread->update(['max_tokens' => 2048]), false],
    'a server\'s token' => [fn ($thread) => $thread->update(['mcp_servers' => [['type' => 'url', 'url' => 'https://mcp.example.com', 'name' => 'crm', 'authorization_token' => 'token-2']]]), false],
    // the threads page: "The request adds, changes, or leaves out a passthrough user profile ID"
    'the user profile' => [fn ($thread) => $thread->update(['user_profile_id' => 'uprof_011CZCjj9iuk6tExBFpaqnCZ']), true],
]);

test('system updated while the turn that creates the thread runs stands, so the next turn throws', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply()), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello']);
    $thread->update(['system' => 'Answer in French.']);
    iterator_to_array($stream);

    expect($thread->parameters()['system'])->toBe('Answer in French.')
        ->and(fn () => $thread->send(['role' => 'user', 'content' => 'And again']))->toThrow(LogicException::class, 'A thread keeps the `system`');

    // one updated to what it was is no change, and a turn's own field goes on as the thread's
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply())]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello'], ['system' => 'Answer in French.']);
    $thread->update(['system' => 'Answer in one short sentence.', 'max_tokens' => 2048]);
    iterator_to_array($stream);

    expect($thread->parameters()['system'])->toBe('Answer in French.');
});

test('a tool input goes back with every {} Claude wrote, from a reply, a stream or a stored thread', function (bool $stream, Closure $store) {
    // the shape the API sends for a call with an empty filter; composed in the default fake's envelope
    $json = str_replace('"INPUT"', '{"filter":{},"page":1,"options":{"0":"a"}}', json_encode([...threadReply()->toArray(), 'content' => [['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'search_orders', 'input' => 'INPUT']], 'stop_reason' => 'tool_use']));
    $reply = CreateResponse::from([...json_decode($json, true), 'content' => EmptyObjects::inputs(json_decode($json, true)['content'], $json, 'content')], MetaInformation::from([]));
    $fake = new ClientFake([$stream ? CreateStreamedResponse::fake($reply) : $reply, threadNotFound(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $sent = $stream ? $thread->sendStream(['role' => 'user', 'content' => 'Hello'])->finalMessage() : $thread->send(['role' => 'user', 'content' => 'Hello']);

    $store($thread, $fake)->send(['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => 'none']]]);

    expect(json_encode(sentTurns($fake)[2]['messages'][1]['content'][0]['input']))->toBe('{"filter":{},"page":1,"options":{"0":"a"}}')
        // what your code reads stays plain arrays
        ->and($sent->content[0]->input)->toBe(['filter' => [], 'page' => 1, 'options' => ['a']]);
})->with(['whole' => false, 'streamed' => true])->with([
    'the thread itself' => [fn ($thread) => $thread],
    'stored as JSON' => [fn ($thread, $fake) => threadOn($fake)->restore(json_encode($thread->toArray()))],
    // a copy of the reply pushed back as arrays is the reply still, and the thread's own copy goes
    'the reply appended again as arrays' => [function ($thread) {
        $thread->append(json_decode(json_encode($thread->messages()[1]), true));

        return $thread;
    }],
]);

test('a request the API cannot thread throws, or goes on without a thread when asked to', function () {
    $unsupported = fn () => BadRequestException::fake(['details' => ['error_code' => 'thread_unsupported_request']]);
    $fake = new ClientFake([$unsupported(), $unsupported(), threadReply()]);

    expect(fn () => threadOn($fake)->send(['role' => 'user', 'content' => 'Hello']))->toThrow(BadRequestException::class);

    threadOn($fake, continueUnthreaded: true)->send(['role' => 'user', 'content' => 'Hello']);

    expect(sentTurns($fake)[2])->not->toHaveKey('thread');
});

test('any other error reaches the caller, and the turn takes its messages back', function () {
    $fake = new ClientFake([RateLimitException::fake(), threadReply()]);
    $thread = threadOn($fake);

    expect(fn () => $thread->send(['role' => 'user', 'content' => 'Hello']))->toThrow(RateLimitException::class)
        ->and($thread->messages())->toBe([]);

    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'And again']]);
});

test('a continue refused with another code, or with none, reaches the caller', function (Closure $error, string $class) {
    $fake = new ClientFake([threadReply(), $error()]);
    $thread = threadOn($fake, continueUnthreaded: true);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    expect(fn () => $thread->send(['role' => 'user', 'content' => 'And again']))->toThrow($class)
        ->and(sentTurns($fake))->toHaveCount(2)
        // the thread stands, for the turn to go again
        ->and($thread->previousMessageId())->toBe('msg_011CgZT9wyRuVTS1vFiVBniU');
})->with([
    // the threads page: a model that doesn't exist is a 404 too, and a request without `previous_message_id` a 400
    'a 404 without a code' => [fn () => NotFoundException::fake(), NotFoundException::class],
    'a 400 without a code' => [fn () => BadRequestException::fake(), BadRequestException::class],
    'a changed field' => [fn () => BadRequestException::fake(['details' => ['error_code' => 'thread_fingerprint_mismatch']]), BadRequestException::class],
]);

test('a turn that would change the system or tools of the thread it continues throws before any request', function () {
    $fake = new ClientFake([threadReply()]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    expect(fn () => $thread->send(['role' => 'user', 'content' => 'And again'], ['system' => 'Answer at length.']))->toThrow(LogicException::class, '`system`')
        ->and(fn () => $thread->send(['role' => 'user', 'content' => 'And again'], ['tools' => [Tool::make('get_time', fn (): string => '')]]))->toThrow(LogicException::class, 'tool_addition')
        ->and($fake->sent(Messages::class))->toHaveCount(1);
});

test('a refused turn is not recorded, and the next turn starts a new thread', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF', '', ['stop_reason' => 'refusal']), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    $third = sentTurns($fake)[2];

    expect($third['thread'])->toBe(['type' => 'create'])
        // the refused turn's message is taken back, for the caller to send again or not
        ->and(array_column($third['messages'], 'role'))->toBe(['user', 'assistant', 'user']);
});

test('a turn handed to a fallback model partway goes back without what the docs leave out of the refused part', function () {
    // composed: the server-side fallback page's table, a block of each kind on both sides of the last fallback block
    $boundary = ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']];
    $reply = threadReply(overrides: [
        'content' => [
            Blocks::thinking('First.'),
            Blocks::serverToolUse(),
            Blocks::webSearchToolResult(),
            $boundary,
            ['type' => 'redacted_thinking', 'data' => 'EmwKAhgBEgy3va3pzix'],
            Blocks::text('Partly'),
            // a block the refusal cut before its first word, which the API refuses empty
            Blocks::text(''),
            ['type' => 'connector_text', 'text' => 'Now the time.'],
            ['type' => 'mcp_tool_use', 'id' => 'mcptoolu_014Q35RayjACSWkSj4X2yov1', 'name' => 'echo', 'server_name' => 'example-mcp', 'input' => ['param1' => 'value1']],
            Blocks::serverToolUse(id: 'srvtoolu_01WYG3ziw53XMcoyKL4XcZmE'),
            Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
            Blocks::toolUse('get_time', ['timezone' => 'Europe/Paris'], 'toolu_01D7FLrfh4GYq7yT1ULFeyMV'),
            $boundary,
            Blocks::thinking('Second.'),
            Blocks::toolUse('get_weather', ['location' => 'Paris']),
        ],
        'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'iterations' => [['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 10, 'output_tokens' => 5]]],
    ]);
    $fake = new ClientFake([$reply, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    // one call before the fallback answered by the caller all the same: it stays, or its result would answer nothing
    $thread->send(['role' => 'user', 'content' => [
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01D7FLrfh4GYq7yT1ULFeyMV', 'content' => '12:00'],
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '15 degrees'],
    ]]);

    $kept = array_map(fn (array $block): string => $block['type'].(isset($block['id']) ? ' '.$block['id'] : ''), sentTurns($fake)[1]['messages'][1]['content']);

    expect($kept)->toBe([
        'server_tool_use srvtoolu_014hJH82Qum7Td6UV8gDXThB',
        'web_search_tool_result',
        'fallback',
        'text',
        'tool_use toolu_01D7FLrfh4GYq7yT1ULFeyMV',
        'fallback',
        'thinking',
        'tool_use toolu_01T1x1fJ34qAmk2tNTrN7Up6',
    ])
        // the history itself keeps the reply whole
        ->and($thread->messages()[1]['content'])->toHaveCount(15)
        ->and($thread->parameters()['messages'][1]['content'])->toHaveCount(8);
});

test('a reply a fallback model wrote starts a new thread on the next turn', function () {
    // composed: the fallback credit guide's iterations, the answer last
    $fallback = threadReply(overrides: ['usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'iterations' => [
        ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 10, 'output_tokens' => 0],
        ['type' => 'fallback_message', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 10, 'output_tokens' => 5],
    ]]]);
    $fake = new ClientFake([$fallback, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[1]['messages'])->toHaveCount(3);
});

test('the container of a reply goes on later turns', function () {
    // composed: the code execution page's container ID on the reply
    $fake = new ClientFake([threadReply(overrides: ['container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['container'])->toBe('container_011CRrLVTn2mHGgrjvFXRUvj');
});

test('a history sent again keeps only the new messages cache breakpoints, and a reply replays byte for byte', function () {
    $tool = Blocks::toolUse('get_time');
    $fake = new ClientFake([threadReply(overrides: ['content' => [$tool], 'stop_reason' => 'tool_use']), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hello', 'cache_control' => ['type' => 'ephemeral']]]]);
    $thread->stopThreading();
    $thread->send(['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $tool['id'], 'content' => '15 degrees', 'cache_control' => ['type' => 'ephemeral']]]]);
    $messages = sentTurns($fake)[1]['messages'];

    expect($messages[0]['content'][0])->toBe(['type' => 'text', 'text' => 'Hello'])
        ->and(json_encode($messages[1]['content'][0]['input']))->toBe('{}')
        ->and($messages[2]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(sentTurns($fake)[1])->not->toHaveKey('thread');
});

test('tools go as their definitions, and the fields of a turn apply to it alone while update() keeps them', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake, ['tools' => [Tool::make('get_time', fn (): string => '')]]);

    $thread->send(['role' => 'user', 'content' => 'Hello'], ['temperature' => 0.5]);
    $thread->update(['max_tokens' => 2048]);
    $thread->send(['role' => 'user', 'content' => 'And again']);
    [$first, $second] = sentTurns($fake);

    expect($first['tools'][0]['name'])->toBe('get_time')
        ->and($first['temperature'])->toBe(0.5)
        ->and($second)->not->toHaveKey('temperature')
        ->and($second['max_tokens'])->toBe(2048)
        ->and($thread->parameters()['max_tokens'])->toBe(2048);
});

test('a fork is independent and starts a new thread, and a thread parameter of your own is refused', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $fork = $thread->fork();
    $fork->send(['role' => 'user', 'content' => 'And again']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[2]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and($fork->messages())->toHaveCount(4)
        ->and(fn () => $thread->send(['role' => 'user', 'content' => 'Hello'], ['thread' => ['type' => 'create']]))->toThrow(InvalidArgumentException::class);
});

test('a streamed turn creates then continues, recorded at its message_stop', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply()), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    expect($thread->sendStream(['role' => 'user', 'content' => 'Hello'])->finalText())->toBe('Hello!');

    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']);
});

test('a stream that ends early records what finished, and the next turn sends it again in a new thread', function () {
    // composed: the streaming page's text events, cut before the block stops
    $cut = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hello']],
    ]);
    $fake = new ClientFake([$cut, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    foreach ($thread->sendStream(['role' => 'user', 'content' => 'Hello']) as $event) {
        //
    }

    $thread->send(['role' => 'user', 'content' => 'And again']);
    $second = sentTurns($fake)[1];

    expect($second['thread'])->toBe(['type' => 'create'])
        ->and($second['messages'])->toBe([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello']]],
            ['role' => 'user', 'content' => 'And again'],
        ]);
});

test('a streamed turn read on after a callback threw is recorded whole, and the next turn continues from it', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply()), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $throws = true;
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello'])->onText(function () use (&$throws): void {
        if ($throws) {
            $throws = false;

            throw new RuntimeException('the cache is down');
        }
    });

    expect(fn () => iterator_to_array($stream))->toThrow(RuntimeException::class)
        ->and($stream->finalText())->toBe('Hello!');

    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']);
});

test('a stream holds the turn until it ends or is dropped, and what is appended meanwhile waits for it', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply()), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello']);

    $thread->append(['role' => 'user', 'content' => 'And again']);

    expect(fn () => $thread->send())->toThrow(LogicException::class, 'in progress');

    unset($stream);
    $thread->send();

    // the stream dropped unread got no reply, so its message is taken back and the thread is still to create
    expect(sentTurns($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'And again']])
        ->and(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create']);
});

test('a held stream whose body fails ends its turn, and the next turn goes on', function () {
    $sent = false;
    $failing = new StreamResponse(CreateStreamedResponse::class, new Psr7Response(200, [], FnStream::decorate(Utils::streamFor(''), [
        'eof' => fn (): bool => false,
        'read' => function () use (&$sent): string {
            if ($sent) {
                throw new RuntimeException('Connection reset by peer');
            }

            $sent = true;

            return "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"id\":\"msg_011CgZT9wyRuVTS1vFiVBniU\",\"type\":\"message\",\"role\":\"assistant\",\"model\":\"claude-haiku-4-5\",\"content\":[],\"stop_reason\":null,\"stop_sequence\":null,\"usage\":{\"input_tokens\":25,\"output_tokens\":1}}}\n\n";
        },
    ])));
    $fake = new ClientFake([$failing, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello']);

    try {
        iterator_to_array($stream);
    } catch (RuntimeException) {
        //
    }

    $thread->send(['role' => 'user', 'content' => 'And again']);

    // the reply had started, so its turn's message stays in the history, sent again in a new thread
    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'Hello'], ['role' => 'user', 'content' => 'And again']]);
});

test('a cut stream drops an unfinished tool call, and send() with nothing new sends its turn again', function () {
    // composed: the streaming page's tool use events, cut while the call's input streams
    $cut = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Let me check.']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'name' => 'get_weather', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"location": "San Fra']],
    ]);
    $fake = new ClientFake([$cut, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello']);
    iterator_to_array($stream);

    $thread->send();

    expect(sentTurns($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']])
        ->and(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create']);
});

test('a reply cut off after a call goes back without it when nothing answers it', function (array $blocks, array $next, array $assistant) {
    // composed: the docs' example blocks, each finished before the stream was cut
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]]];

    foreach ($blocks as $index => $block) {
        array_push($events, ['type' => 'content_block_start', 'index' => $index, 'content_block' => $block], ['type' => 'content_block_stop', 'index' => $index]);
    }

    $fake = new ClientFake([CreateStreamedResponse::fake($events), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    iterator_to_array($thread->sendStream(['role' => 'user', 'content' => 'Hello']));
    $whole = count($thread->messages()[1]['content']);

    $thread->send($next);

    expect(json_encode(sentTurns($fake)[1]['messages']))->toBe(json_encode([['role' => 'user', 'content' => 'Hello'], ...$assistant, $next]))
        ->and($whole)->toBe(count($blocks));
})->with(function (): array {
    $text = Blocks::text('Let me check.');
    $call = Blocks::toolUse('get_weather', ['location' => 'Paris']);
    $search = Blocks::serverToolUse();
    $again = ['role' => 'user', 'content' => 'And again'];
    $result = ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => '15 degrees']]];
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']];

    return [
        'a server tool still running' => [[$text, $search], $again, [['role' => 'assistant', 'content' => [$text]]]],
        'a tool call, then a new message' => [[$text, $call], $again, [['role' => 'assistant', 'content' => [$text]]]],
        'nothing but the call' => [[$call], $again, []],
        'a tool call the next message answers' => [[$text, $call], $result, [['role' => 'assistant', 'content' => [$text, $call]]]],
        'a server tool with its result' => [[$search, Blocks::webSearchToolResult()], $again, [['role' => 'assistant', 'content' => [$search, Blocks::webSearchToolResult()]]]],
        'nothing but the note that a fallback model takes over' => [[$fallback], $again, []],
        'only what the refused model left before that note' => [[Blocks::thinking('Let me think.'), $call, $fallback], $again, []],
    ];
});

test('a reply that ran out of tokens on a tool call goes back without the call, in a new thread', function () {
    $call = Blocks::toolUse('get_weather', ['location' => 'San Fra']);
    // composed: a reply cut off by its max_tokens
    $cut = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'max_tokens', 'content' => [Blocks::text('Let me check.'), $call]]);
    $fake = new ClientFake([$cut, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), $cut, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $last = $thread->lastMessage()?->content;

    $thread->send(['role' => 'user', 'content' => 'And again']);

    // with nothing new to send, the turn goes again
    $again = threadOn($fake);
    $again->send(['role' => 'user', 'content' => 'Hello']);
    $again->send();

    expect($last)->toHaveCount(2)
        ->and(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[1]['messages'])->toBe([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => [Blocks::text('Let me check.')]],
            ['role' => 'user', 'content' => 'And again'],
        ])
        ->and(sentTurns($fake)[3]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']]);
});

test('a reply that ran out of tokens in its text continues its thread', function () {
    $fake = new ClientFake([
        CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'max_tokens', 'content' => [Blocks::serverToolUse(), Blocks::webSearchToolResult(), Blocks::text('Hel')]]),
        threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'),
    ]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']);
});

test('parameters() rebuild a thread without the cache breakpoints of answered messages', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, continueUnthreaded: true);
    $thread->send(['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hello', 'cache_control' => ['type' => 'ephemeral']]]]);
    $thread->append(['role' => 'user', 'content' => [['type' => 'text', 'text' => 'And again', 'cache_control' => ['type' => 'ephemeral']]]]);

    $parameters = $thread->parameters();

    expect($parameters['messages'][0]['content'][0])->toBe(['type' => 'text', 'text' => 'Hello'])
        ->and($parameters['messages'][2]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($parameters)->not->toHaveKey('thread')
        ->and($thread->continuesUnthreaded())->toBeTrue();
});

test('a caller container without an id takes the reply one, an explicit null included', function () {
    // composed: the code execution page's container ID, and the skills container shape
    $fake = new ClientFake([threadReply(overrides: ['container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, ['container' => ['id' => null, 'skills' => [['type' => 'anthropic', 'skill_id' => 'pptx', 'version' => 'latest']]]]);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['container'])->toBe(['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'skills' => [['type' => 'anthropic', 'skill_id' => 'pptx', 'version' => 'latest']]]);
});

test('a request the API cannot thread mid-way goes on without a thread when asked to', function () {
    $fake = new ClientFake([threadReply(), BadRequestException::fake(['details' => ['error_code' => 'thread_unsupported_request']]), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, continueUnthreaded: true);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[2])->not->toHaveKey('thread')
        ->and(sentTurns($fake)[2]['messages'])->toHaveCount(3);
});

test('setMessages() keeps the thread for a history that starts with what was sent, and starts over for any other', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $thread->setMessages([...$thread->messages(), ['role' => 'user', 'content' => 'And again']]);
    $thread->send();

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and(sentTurns($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'And again']]);

    $thread->setMessages([['role' => 'user', 'content' => 'Hello']]);
    $thread->send();

    expect(sentTurns($fake)[2]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[2]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']]);
});

test('parameters() give plain arrays, and a history with an empty tool input sends it as an object', function () {
    $tool = Blocks::toolUse('get_time');
    $fake = new ClientFake([threadReply(overrides: ['content' => [$tool], 'stop_reason' => 'tool_use']), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $parameters = $thread->parameters();

    // a cache that unserializes no classes, or JSON, gets the history back as it was
    expect($parameters['messages'][1]['content'][0]['input'])->toBe([])
        ->and(serialize($parameters))->not->toContain('ArrayObject');

    $rebuilt = $fake->messages()->thread(json_decode((string) json_encode($parameters), true));
    $rebuilt->send(['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $tool['id'], 'content' => '15 degrees']]]);

    expect(json_encode(sentTurns($fake)[1]['messages'][1]['content'][0]['input']))->toBe('{}');
});

test('a reply that never matched its schema is not recorded, streamed or not, and its message goes again in a new thread', function (bool $stream) {
    // composed: the page on output that never matches says content can be empty, or JSON cut short, and stop_details null
    $failed = threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF', '{"name": "Jo', ['stop_reason' => 'schema_enforcement_failed', 'stop_details' => null]);
    $fake = new ClientFake([threadReply(), $stream ? CreateStreamedResponse::fake($failed) : $failed, threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $reply = $stream ? $thread->sendStream(['role' => 'user', 'content' => 'And again'])->finalMessage() : $thread->send(['role' => 'user', 'content' => 'And again']);
    $kept = $thread->messages();
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect($reply->stop_reason)->toBe('schema_enforcement_failed')
        ->and(array_column($kept, 'role'))->toBe(['user', 'assistant'])
        ->and(sentTurns($fake)[2]['thread'])->toBe(['type' => 'create'])
        ->and(array_column(sentTurns($fake)[2]['messages'], 'role'))->toBe(['user', 'assistant', 'user']);
})->with(['plain' => false, 'streamed' => true]);

test('staged messages stay when the reply never matched its schema, so send() with nothing new tries again', function () {
    $result = ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees']]];
    $call = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'content' => [Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9')], 'stop_reason' => 'tool_use']);
    $fake = new ClientFake([$call, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF', '', ['stop_reason' => 'schema_enforcement_failed']), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->append($result);
    $thread->send();
    $thread->send();

    expect(sentTurns($fake)[2]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[2]['messages'][2])->toBe($result)
        ->and($thread->messages())->toHaveCount(4);
});

test('what a stream cut short under a schema had sent never goes back, dropped or ended by an error event', function (array $fields, int $count, bool $error) {
    // composed: the streaming page's text events, cut before the block stops
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Let me check.']],
        ['type' => 'content_block_stop', 'index' => 0],
        // closed, but the strict tool use page says that isn't enough to run it
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'name' => 'get_weather', 'input' => []]],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'text_delta', 'text' => '{"name": "Jo']],
        ...($error ? [['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]] : []),
    ];
    $fake = new ClientFake([CreateStreamedResponse::fake($events), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, $fields);

    try {
        iterator_to_array($thread->sendStream(['role' => 'user', 'content' => 'Hello']));
    } catch (OverloadedException) {
        // the error event's
    }

    $recorded = array_filter(array_column($thread->messages(), 'role'), fn (string $role): bool => $role === 'assistant');
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect($recorded)->toHaveCount($count)
        ->and(array_filter(array_column(sentTurns($fake)[1]['messages'], 'role'), fn (string $role): bool => $role === 'assistant'))->toHaveCount($count);
})->with([
    'structured output' => [['output_config' => ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]]], 0],
    'the deprecated output_format' => [['output_format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]], 0],
    'a strict definition' => [['tools' => [['name' => 'get_weather', 'strict' => true, 'input_schema' => ['type' => 'object']]]], 0],
    'a strict Tool' => [['tools' => [Tool::make('get_weather', fn (string $location): string => $location, options: ['strict' => true])]], 0],
    'a fallback\'s own format' => [['fallbacks' => [['model' => 'claude-opus-5-5', 'output_config' => ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]]]]], 0],
    'a strict tool added by a message' => [['messages' => [['role' => 'system', 'content' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'get_weather', 'strict' => true, 'input_schema' => ['type' => 'object']]]]]]]], 0],
    'a strict tool added inside a block' => [['messages' => [['role' => 'user', 'content' => [['type' => 'mid_conv_system', 'content' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'get_weather', 'strict' => true, 'input_schema' => ['type' => 'object']]]]]]]]]], 0],
    'a strict tool a compaction kept' => [['messages' => [['role' => 'assistant', 'content' => [['type' => 'compaction', 'content' => 'Summary.', 'tool_changes' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'get_weather', 'strict' => true, 'input_schema' => ['type' => 'object']]]]]]]]]], 1],
    'a tool added without strict' => [['messages' => [['role' => 'system', 'content' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'get_weather', 'input_schema' => ['type' => 'object']]]]]]]], 1],
    'neither' => [['output_config' => ['effort' => 'low']], 1],
])->with(['dropped' => false, 'an error event' => true]);

test('a call kept at a stop sequence goes back without it, in a new thread', function () {
    // the later-models page: at a stop sequence the response can keep a cut-off call
    $cut = CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => 'stop_sequence', 'content' => [Blocks::text('Let me check.'), Blocks::toolUse('get_weather', ['location' => 'San Fra'])]]);
    $fake = new ClientFake([$cut, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);

    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread'])->toBe(['type' => 'create'])
        ->and(sentTurns($fake)[1]['messages'][1])->toBe(['role' => 'assistant', 'content' => [Blocks::text('Let me check.')]]);
});

test('a system message nothing answered goes after the next user message, which the API refuses right after one', function () {
    // composed: the mid-conversation system messages page's order, its stream dropped before any output
    $dropped = CreateStreamedResponse::fake([['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]]]);
    $fake = new ClientFake([$dropped, threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), alreadyContinued(), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);
    $user = fn (string $text): array => ['role' => 'user', 'content' => $text];
    $system = ['role' => 'system', 'content' => 'Plan mode is off. You can edit files.'];
    $effort = ['role' => 'system', 'content' => [], 'output_config' => ['effort' => 'low']];

    iterator_to_array($thread->sendStream([$user('Hello'), $system]));
    $thread->send([$user('And again'), $effort]);
    // the history goes whole again, in the same order, and a message that only sets the effort stays where it is
    $thread->send([$effort, $user('Once more')]);
    [, $second, , $fourth] = sentTurns($fake);

    expect($second['messages'])->toBe([$user('Hello'), $user('And again'), $system, $effort])
        ->and($fourth['messages'])->toBe([...$second['messages'], ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello!']]], $effort, $user('Once more')])
        ->and($thread->messages()[1])->toBe($system);
});

test('a thread that continues puts a system message after the user message that follows it too', function () {
    // composed: a tool taken away while its call's result waited, then the user's next message
    $fake = new ClientFake([threadReply(overrides: ['stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_1')]]), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $result = ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '15 degrees']]];
    $removal = ['role' => 'system', 'content' => [['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'get_weather']]]];
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->append($result, $removal);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread']['type'])->toBe('continue')
        ->and(sentTurns($fake)[1]['messages'])->toBe([$result, ['role' => 'user', 'content' => 'And again'], $removal]);
});

test('what a refused turn sent without being given it comes off, back to where a user message can follow', function (array $history, CreateResponse $reply, ?array $staged, array $roles) {
    $fake = new ClientFake([$reply]);
    $thread = threadOn($fake);
    $thread->send($history);
    $thread->append(...($staged === null ? [] : [$staged]));
    $thread->takeBackRefused(resumed: true);

    expect(array_column($thread->messages(), 'role'))->toBe($roles)
        ->and($thread->previousMessageId())->toBe($reply->stop_reason === 'end_turn' ? $reply->id : null);
})->with(function (): array {
    $user = ['role' => 'user', 'content' => 'Hello'];
    $result = fn (string $id): array => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => '15 degrees']]];
    $call = fn (string $id, array $more = []): array => ['type' => 'tool_use', 'id' => $id, 'name' => 'get_weather', 'input' => ['location' => 'Paris'], ...$more];
    // composed: the programmatic tool calling page's call from code execution
    $caller = ['caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_1']];
    $code = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'code_execution', 'input' => ['code' => 'await get_weather()']];
    $replied = fn (array $content, string $stop = 'tool_use'): CreateResponse => CreateResponse::fake(['content' => $content, 'stop_reason' => $stop]);

    return [
        'the results of a call, with the call' => [[$user], $replied([$call('toolu_1')]), $result('toolu_1'), ['user']],
        'a call the caller wrote, answered, stays' => [[$user, ['role' => 'assistant', 'content' => [$call('toolu_0')]], $result('toolu_0')], $replied([$call('toolu_1')]), $result('toolu_1'), ['user', 'assistant', 'user']],
        'a round whose code execution never ended goes too' => [[$user, ['role' => 'assistant', 'content' => [$code, $call('toolu_0', $caller)]], $result('toolu_0')], $replied([$call('toolu_1', $caller)]), $result('toolu_1'), ['user']],
        'a paused turn, not the message it was answering' => [[$user], $replied([$code], 'pause_turn'), null, ['user']],
        // composed: a threshold compaction set to pause after it, so nothing answered the turn's messages, a call the caller wrote among them
        'every message before a compaction\'s pause' => [[$user, ['role' => 'assistant', 'content' => [$call('toolu_0')]], $result('toolu_0')], $replied([['type' => 'compaction', 'content' => 'The user said hello.']], 'compaction'), null, []],
        'a finished exchange stays' => [[$user], $replied([Blocks::text('Hello!')], 'end_turn'), null, ['user', 'assistant']],
    ];
});
