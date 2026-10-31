<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\Tool;

// The turns are the official SDK's thread example; the replies use the docs' block examples (`Blocks`) and the streaming
// page's container, and the MCP listing is the connector page's, with a composed empty `properties`.

/**
 * A reply holding every kind of block a stored conversation has to replay as it came.
 */
function stateReply(): CreateResponse
{
    return threadReply(overrides: ['stop_reason' => 'tool_use', 'container' => ['id' => 'container_xyz789', 'expires_at' => '2026-01-20T14:30:00Z'], 'content' => [
        // composed: the thinking text
        Blocks::thinking('The user wants the time; the tool takes no input.'),
        Blocks::serverToolUse(),
        Blocks::webSearchToolResult(),
        // composed: the connector page's listing, its tool without parameters
        ['type' => 'mcp_tool_listing', 'mcp_server_name' => 'example-mcp', 'tools' => [['name' => 'ping', 'description' => 'Returns pong.', 'input_schema' => ['type' => 'object', 'properties' => []]]]],
        ['type' => 'compaction', 'content' => 'The user asked about the weather in Paris and a sum.'],
        Blocks::toolUse('get_time'),
    ]]);
}

/**
 * The state a thread stores, through JSON and back as arrays, as a database column gives it.
 *
 * @return array<array-key, mixed>
 */
function throughJson(MessageThread $thread): array
{
    return json_decode((string) json_encode($thread->toArray()), true, flags: JSON_THROW_ON_ERROR);
}

test('a replayed conversation rebuilt from its state sends every block as it came, a tool call without input as {}', function () {
    $fake = new ClientFake([stateReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $thread->stopThreading();
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $before = json_encode($thread->messages());

    $restored = $fake->messages()->thread()->restore(throughJson($thread));
    $restored->send(['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '12:00']]]);
    $sent = sentTurns($fake)[1];

    expect(json_encode($restored->messages()))->toStartWith(substr((string) $before, 0, -1))
        ->and($sent)->not->toHaveKey('thread')
        ->and($sent['system'])->toBe('Answer in one short sentence.')
        ->and($sent['container'])->toBe('container_xyz789')
        ->and(json_encode($sent['messages'][1]))->toBe(json_encode(['role' => 'assistant', 'content' => stateReply()->toArray()['content']]))
        ->and(json_encode($sent['messages'][1]['content'][3]['tools'][0]['input_schema']))->toBe('{"type":"object","properties":{}}')
        ->and(json_encode($sent['messages'][1]['content'][5]['input']))->toBe('{}')
        ->and($restored->lastMessage()?->id)->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF');
});

test('a threaded conversation rebuilt from its state continues the thread with only the new messages', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, ['tools' => [Tool::make('get_time', fn (): string => '12:00')]]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $state = throughJson($thread);
    $restored = $fake->messages()->thread()->restore($state);
    $restored->send(['role' => 'user', 'content' => 'And again']);
    $sent = sentTurns($fake)[1];

    expect($state['next'])->toBe('continue')
        ->and($state['parameters']['tools'][0]['name'])->toBe('get_time')
        ->and($sent['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and($sent['messages'])->toBe([['role' => 'user', 'content' => 'And again']])
        ->and($sent)->not->toHaveKey('system');
});

test('the state as JSON text keeps every empty object, an unknown block\'s too, and its staged messages', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, ['metadata' => new ArrayObject]);
    $thread->stopThreading();
    // composed: a block of a type the client doesn't know, with an object field it can't tell from a list
    $thread->send(['role' => 'user', 'content' => [Blocks::text('Hello'), ['type' => 'future_block', 'settings' => new ArrayObject]]]);
    $thread->append(['role' => 'user', 'content' => 'And again']);

    $json = (string) json_encode($thread->toArray());
    $restored = $fake->messages()->thread()->restore($json);
    $restored->send();

    expect($json)->toContain('"metadata":{}')->toContain('"settings":{}')
        ->and($thread->toArray()['staged'])->toBe(1)
        ->and(json_encode($restored->toArray()['messages'][0]))->toBe(json_encode($thread->messages()[0]))
        ->and(json_encode(sentTurns($fake)[1]['metadata']))->toBe('{}')
        ->and(json_encode(sentTurns($fake)[1]['messages'][0]['content'][1]))->toBe('{"type":"future_block","settings":{}}')
        ->and(sentTurns($fake)[1]['messages'][2])->toBe(['role' => 'user', 'content' => 'And again'])
        ->and(MessageThread::sameMessage($restored->messages()[1], $thread->lastMessage() ?? []))->toBeTrue()
        ->and(fn () => $thread->restore('[1, 2'))->toThrow(InvalidArgumentException::class, "its JSON isn't an object");
});

test('a reply whose stream ended early comes back as one, and the next turn sends its turn again', function () {
    $fake = new ClientFake([threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake);
    $state = [
        'parameters' => ['model' => 'claude-haiku-4-5', 'max_tokens' => 1024],
        'messages' => [
            ['role' => 'user', 'content' => 'Hello'],
            // composed: the start of a reply its stream cut off
            ['role' => 'assistant', 'content' => [Blocks::text('Hel')], 'response' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]], 'partial' => true],
        ],
        'staged' => 0,
        'next' => 'create',
        'anchor' => null,
    ];

    $thread->restore($state)->send();

    expect(sentTurns($fake)[0]['messages'])->toBe([['role' => 'user', 'content' => 'Hello']])
        ->and($thread->toArray()['messages'][1]['response']['id'])->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF');
});

test('a fork at a message keeps the history up to it and starts a new thread', function () {
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF'), threadReply('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = threadOn($fake);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $thread->send(['role' => 'user', 'content' => 'And again']);

    $fork = $thread->fork(at: 2);
    $fork->send(['role' => 'user', 'content' => 'Something else']);
    $sent = sentTurns($fake)[2];

    expect($sent['thread'])->toBe(['type' => 'create'])
        ->and(array_column($sent['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($sent['messages'][2]['content'])->toBe('Something else')
        ->and($thread->messages())->toHaveCount(4)
        ->and($thread->fork(at: 0)->messages())->toBe([])
        ->and(fn () => $thread->fork(at: 5))->toThrow(InvalidArgumentException::class, "A fork keeps 0 to 4 of the thread's messages, 5 asked for.");
});

test('a state that is not one toArray() gives throws', function (array $state, string $message) {
    expect(fn () => threadOn(new ClientFake)->restore($state))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no messages' => [['parameters' => [], 'staged' => 0, 'next' => 'create', 'anchor' => null], "The state isn't a message thread's, as toArray() gives it."],
    'a continue without an anchor' => [['parameters' => [], 'messages' => [], 'staged' => 0, 'next' => 'continue', 'anchor' => null], "The state isn't a message thread's, as toArray() gives it."],
    'a message without a role' => [['parameters' => [], 'messages' => [['content' => 'Hello']], 'staged' => 0, 'next' => 'create', 'anchor' => null], 'a message needs its role'],
    'a reply without usage' => [['parameters' => [], 'messages' => [['role' => 'assistant', 'content' => [], 'response' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn']]], 'staged' => 0, 'next' => 'create', 'anchor' => null], 'a reply needs its id, type, role, model, stop reason, content blocks and usage'],
    'a reply without its type' => [['parameters' => [], 'messages' => [['role' => 'assistant', 'content' => [], 'response' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]], 'staged' => 0, 'next' => 'create', 'anchor' => null], 'a reply needs its id, type, role, model'],
    'a block that is not one' => [['parameters' => [], 'messages' => [['role' => 'assistant', 'content' => ['hi'], 'response' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]], 'staged' => 0, 'next' => 'create', 'anchor' => null], 'content blocks'],
    'a reply that does not build' => [['parameters' => [], 'messages' => [['role' => 'assistant', 'content' => [], 'response' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'stop_reason' => 'end_turn', 'container' => 'container_xyz789', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]], 'staged' => 0, 'next' => 'create', 'anchor' => null], "a reply doesn't build"],
    'a thread parameter' => [['parameters' => ['thread' => ['type' => 'create']], 'messages' => [], 'staged' => 0, 'next' => 'create', 'anchor' => null], 'A message thread sets `thread` on each request itself.'],
]);

test('a reply\'s tool definitions go back with {} where their schema takes an object', function () {
    // composed: the connector page's listing and a tool change in the shape the runner sends one, their schemas with
    // empty objects, decoded into arrays
    $listing = '{"type":"mcp_tool_listing","mcp_server_name":"example-mcp","tools":[{"name":"ping","input_schema":{"type":"object","properties":{}}}]}';
    $change = '{"type":"compaction","content":"Summary.","tool_changes":[{"type":"tool_addition","tool":{"type":"tool_definition","definition":{"name":"ping","input_schema":{"type":"object","properties":{"filters":{"type":"object","properties":{}}}}}}}]}';

    expect(json_encode(CreateResponseContent::from(json_decode($listing, true))->toArray()))->toBe($listing)
        ->and(json_encode(CreateResponseContent::from(json_decode($change, true))->toArray()))->toBe($change);
});

test('a thread rebuilt from parameters() sends a tool addition\'s schema with {}, and toArray() leaves an MCP token out', function () {
    $fake = new ClientFake([threadReply()]);
    $addition = ['role' => 'system', 'content' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => Tool::make('get_time', fn (): string => '12:00')->toArray()]]]];
    $thread = threadOn($fake, ['mcp_servers' => [['type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse', 'name' => 'example-mcp', 'authorization_token' => 'YOUR_TOKEN']]]);
    $thread->append(['role' => 'user', 'content' => 'Hello'], $addition);

    $fake->messages()->thread($thread->parameters())->send();

    expect(json_encode(sentTurns($fake)[0]['messages'][1]['content'][0]['tool']['definition']['input_schema']))->toBe('{"type":"object","properties":{},"required":[],"additionalProperties":false}')
        ->and(json_encode($thread->toArray()))->not->toContain('YOUR_TOKEN')
        ->and($thread->toArray()['parameters']['mcp_servers'][0])->toBe(['type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse', 'name' => 'example-mcp']);
});

test('the tool definitions a history\'s messages carry go out with {} after a round trip through plain arrays', function () {
    // composed: a reply with the connector page's listing and a compaction's tool change, and the runner's addition
    // inside a mid-conversation system block, every schema without parameters
    $schema = ['type' => 'object', 'properties' => []];
    $reply = threadReply(overrides: ['content' => [
        ['type' => 'mcp_tool_listing', 'mcp_server_name' => 'example-mcp', 'tools' => [['name' => 'ping', 'input_schema' => $schema]]],
        ['type' => 'compaction', 'content' => 'Summary.', 'tool_changes' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'ping', 'input_schema' => $schema]]]]],
    ]]);
    $fake = new ClientFake([threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $system = ['role' => 'system', 'content' => [['type' => 'mid_conv_system', 'content' => [['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => ['name' => 'get_time', 'input_schema' => $schema]]]]]]];
    $parameters = ['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello'], ['role' => 'assistant', 'content' => $reply->toArray()['content']], $system, ['role' => 'user', 'content' => 'And again']]];

    $fake->messages()->thread(json_decode((string) json_encode($parameters), true))->send();
    $sent = json_encode(sentTurns($fake)[0]['messages']);

    expect(substr_count((string) $sent, '"properties":{}'))->toBe(3)
        ->and($sent)->not->toContain('"properties":[]');
});

test('tools given as arrays keep their thread after a round trip, and an empty state is one', function () {
    // composed: a tool of your own whose object option defaults to an empty object
    $tool = ['name' => 'search', 'description' => 'Search records', 'input_schema' => ['type' => 'object', 'properties' => ['options' => ['type' => 'object', 'default' => []]]]];
    $fake = new ClientFake([threadReply(), threadReply('msg_011CgZT9zeQfqX2AGTJXoTEF')]);
    $thread = threadOn($fake, ['tools' => [$tool]]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);

    $fake->messages()->thread()->restore((string) json_encode($thread->toArray()))->send(['role' => 'user', 'content' => 'And again']);

    expect(sentTurns($fake)[1]['thread']['type'])->toBe('continue')
        ->and(json_encode(sentTurns($fake)[0]['tools'][0]['input_schema']))->toBe('{"type":"object","properties":{"options":{"type":"object","default":{}}}}')
        ->and(threadOn(new ClientFake)->restore('{"parameters":{},"messages":[],"staged":0,"next":"create","anchor":null}')->messages())->toBe([])
        ->and(fn () => threadOn(new ClientFake)->restore('{}'))->toThrow(InvalidArgumentException::class, "The state isn't a message thread's, as toArray() gives it.");
});

test('toArray() and restore() wait for a turn in progress', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(threadReply())]);
    $thread = threadOn($fake);
    $stream = $thread->sendStream(['role' => 'user', 'content' => 'Hello']);

    expect(fn () => $thread->toArray())->toThrow(LogicException::class, 'Another turn is in progress')
        ->and(fn () => $thread->restore(['parameters' => [], 'messages' => [], 'staged' => 0, 'next' => 'create', 'anchor' => null]))->toThrow(LogicException::class, 'Another turn is in progress');

    $stream->finalMessage();
    expect($thread->toArray()['messages'])->toHaveCount(2);
});
