<?php

declare(strict_types=1);

use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateResponseContentFallbackModel;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Schema\Schema;
use Anthropic\Tools\Tool;

test('from', function () {
    $result = CreateResponseContent::from(messagesCompletion()['content'][0]);

    expect($result)
        ->type->toBe('text')
        ->text->toBe("Hello! I'm Claude, an AI assistant. How can I help you today?");
});

test('from tool calls response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithToolCalls()['content'][1]);

    expect($result)
        ->type->toBe('tool_use')
        ->id->toBe('toolu_016udJr9epWhTNC8Ec1mnVQf')
        ->name->toBe('get_weather')
        ->input->toBe(['location' => 'San Francisco, CA']);
});

test('to array', function () {
    $result = CreateResponseContent::from(messagesCompletion()['content'][0]);

    expect($result->toArray())
        ->toBe(messagesCompletion()['content'][0]);
});

test('to array from tool calls response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithToolCalls()['content'][1]);

    expect($result->toArray())
        ->toBe(messagesCompletionWithToolCalls()['content'][1]);
});

test('from thinking response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithThinking()['content'][0]);

    expect($result)
        ->type->toBe('thinking')
        ->thinking->toBe('Let me analyze this step by step...')
        ->signature->toBe('WaUjzkypQ2mUEVM36O2Txu');
});

test('from redacted thinking response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithThinking()['content'][1]);

    expect($result)
        ->type->toBe('redacted_thinking')
        ->data->toBe('EmwKAhgBEgy3va3pzix/LafPsn4a');
});

test('to array from thinking response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithThinking()['content'][0]);

    expect($result->toArray())
        ->toBe(messagesCompletionWithThinking()['content'][0]);
});

test('to array from redacted thinking response', function () {
    $result = CreateResponseContent::from(messagesCompletionWithThinking()['content'][1]);

    expect($result->toArray())
        ->toBe(messagesCompletionWithThinking()['content'][1]);
});

test('from fallback block', function () {
    $result = CreateResponseContent::from(messagesCompletionWithFallback()['content'][0]);

    expect($result)
        ->type->toBe('fallback')
        ->from->toBeInstanceOf(CreateResponseContentFallbackModel::class)
        ->from->model->toBe('claude-fable-5')
        ->to->toBeInstanceOf(CreateResponseContentFallbackModel::class)
        ->to->model->toBe('claude-opus-4-8');
});

test('to array from fallback block', function () {
    $result = CreateResponseContent::from(messagesCompletionWithFallback()['content'][0]);

    expect($result->toArray())
        ->toBe(messagesCompletionWithFallback()['content'][0]);
});

test('from compaction block', function () {
    $result = CreateResponseContent::from(messagesCompletionWithCompaction()['content'][0]);

    expect($result)
        ->type->toBe('compaction')
        ->content->toBe('Summary of the conversation: The user requested help building a web scraper')
        ->from->toBeNull()
        ->to->toBeNull();
});

test('to array from compaction block', function () {
    $result = CreateResponseContent::from(messagesCompletionWithCompaction()['content'][0]);

    expect($result->toArray())
        ->toBe(messagesCompletionWithCompaction()['content'][0]);
});

/**
 * A reply as the API sends it, its tool call's input this JSON. Composed in the docs tool use reply's envelope, its usage
 * with an empty object too, since only a tool input keeps one.
 */
function replyWithInput(string $input): string
{
    return '{"id":"msg_01Aq9w938a90dw8q","type":"message","role":"assistant","model":"claude-opus-5","stop_sequence":null,"stop_reason":"tool_use","container":{},"usage":{"input_tokens":472,"output_tokens":89},"content":[{"type":"text","text":"{}"},{"type":"tool_use","id":"toolu_01A09q90qw90lq917835lq9","name":"get_weather","input":'.$input.'}]}';
}

test('a reply\'s tool input goes back as Claude wrote it, and reads as plain arrays', function (string $input, array $read) {
    $history = [];
    $response = historyClient($history, replyWithInput($input))->messages()->create(['model' => 'claude-opus-5', 'max_tokens' => 1024, 'messages' => []]);
    $block = $response->toArray()['content'][1];

    expect(json_encode($block['input']))->toBe($input)
        ->and($response->content[1]->input)->toBe($read)
        ->and($response->container)->toBe([]);

    // a block handed out is a copy: writing to it changes nothing here
    if (($block['input']['filter'] ?? null) instanceof ArrayObject) {
        $block['input']['filter']['status'] = 'open';
    }

    expect(json_encode($response->toArray()['content'][1]['input']))->toBe($input);
})->with([
    'no input' => ['{}', []],
    'nothing empty' => ['{"location":"Paris"}', ['location' => 'Paris']],
    'an empty object and an empty list' => ['{"filter":{},"tags":[]}', ['filter' => [], 'tags' => []]],
    'deep' => ['{"a":[{"b":{"c":{}}}]}', ['a' => [['b' => ['c' => []]]]]],
    'names that count from 0' => ['{"0":"a","1":{}}', ['a', []]],
    // a name PHP's objects can't have, so the input is what arrays make of it
    'a name that starts with a NUL' => ['{"\u0000a":1,"tags":[]}', ["\0a" => 1, 'tags' => []]],
]);

test('a batch result and a stream keep a tool input too', function () {
    $input = '{"filter":{},"page":1}';
    $history = [];
    $results = historyClient($history, '{"custom_id":"my-second-request","result":{"type":"succeeded","message":'.replyWithInput($input)."}}\n")
        ->batches()->results('msgbatch_013Zva2CMHLNnXjNJJKqJ2EF');
    $stream = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => [...json_decode(replyWithInput('{}'), true), 'content' => []]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_weather', 'input' => new ArrayObject]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"filter":{},']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '"page":1}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_stop'],
    ]);

    foreach ($results as $result) {
        expect(json_encode($result->toArray()['result']['message']['content'][1]['input']))->toBe($input);
    }

    expect(json_encode($stream->finalMessage()->toArray()['content'][0]['input']))->toBe($input)
        ->and($stream->finalMessage()->content[0]->input)->toBe(['filter' => [], 'page' => 1]);
});

test('an input with a name PHP\'s objects can\'t have loses its empty objects and nothing else', function () {
    $input = '{"\u0000a":1,"filter":{}}';
    $history = [];
    $response = historyClient($history, replyWithInput($input))->messages()->create(['model' => 'claude-opus-5', 'max_tokens' => 1024, 'messages' => []]);
    $stream = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => [...json_decode(replyWithInput('{}'), true), 'content' => []]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_weather', 'input' => new ArrayObject]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $input]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_stop'],
    ]);

    expect($response->content[1]->input)->toBe(["\0a" => 1, 'filter' => []])
        ->and($stream->finalMessage()->content[0]->input)->toBe(["\0a" => 1, 'filter' => []]);
});

test('a tool gets plain arrays from a block toArray() gives, an empty object nested in it too', function () {
    $block = CreateResponseContent::from(['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'search_orders', 'input' => ['filter' => new ArrayObject, 'page' => 1]])->toArray();
    $tool = Tool::make('search_orders', fn (array $input): string => json_encode($input), options: ['input_schema' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'object'], 'page' => ['type' => 'integer']]]]);

    expect($tool->result($block))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '{"filter":[],"page":1}'])
        ->and($tool->call($block['input']))->toBe('{"filter":[],"page":1}')
        ->and(Schema::errors($block['input'], $tool->inputSchema))->toBe([]);
});
