<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\UnsupportedMcpValueException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Mcp\Mcp;
use Anthropic\Tools\Mcp\McpServer;
use Anthropic\Tools\Mcp\McpTool;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

test('an MCP tool definition becomes the tool the runner sends, the definition\'s other keys left out', function () {
    $tool = Mcp::tool(mcpWeatherTool(), fn (string $name, array $arguments): array => mcpWeatherResult(), ['cache_control' => ['type' => 'ephemeral'], 'defer_loading' => true]);

    expect($tool)->toBeInstanceOf(McpTool::class)
        ->and($tool->toArray())->toBe([
            'name' => 'get_weather',
            'description' => 'Get current weather information for a location',
            'input_schema' => ['type' => 'object', 'properties' => ['location' => ['type' => 'string', 'description' => 'City name or zip code']], 'required' => ['location']],
            'cache_control' => ['type' => 'ephemeral'],
            'defer_loading' => true,
        ])
        ->and(array_map(fn (McpTool $tool): mixed => $tool->toArray()['name'], Mcp::tools([mcpWeatherTool(), mcpJson('{"name": "calculate_sum", "description": "Add two numbers", "inputSchema": {"type": "object", "properties": {"a": {"type": "number"}, "b": {"type": "number"}}, "required": ["a", "b"]}}')], fn (string $name, array $arguments): array => [])))
        ->toBe(['get_weather', 'calculate_sum']);
});

test('an empty object comes back as {} wherever a schema takes only an object, and nowhere else', function () {
    // composed: the shapes an MCP client's decoding turns into [], with a property named like a keyword
    $json = '{"type":"object","properties":{"properties":{},"filters":{"type":"object","properties":{}},"tags":{"type":"array","items":{}},"pair":{"type":"array","items":[{},{"type":"string"}]},"either":{"anyOf":[{},{"type":"null"}]},"map":{"type":"object","additionalProperties":{}},"labels":{"type":"array","items":{"type":"string"},"default":[]}},"$defs":{},"required":["filters"]}';
    $tool = Mcp::tool(['name' => 'search', 'inputSchema' => mcpJson($json)], fn (string $name, array $arguments): array => []);

    expect(json_encode($tool->toArray()['input_schema']))->toBe($json)
        // the specification's get_current_time, as it is
        ->and(json_encode(Mcp::tool(mcpJson('{"name": "get_current_time", "description": "Returns the current server time", "inputSchema": {"type": "object", "additionalProperties": false}}'), fn (string $name, array $arguments): array => [])->toArray()['input_schema']))
        ->toBe('{"type":"object","additionalProperties":false}')
        // composed: a tool without parameters that lists none
        ->and(json_encode(Mcp::tool(['name' => 'get_current_time', 'inputSchema' => mcpJson('{"type": "object", "properties": {}}')], fn (string $name, array $arguments): array => [])->toArray()['input_schema']))
        ->toBe('{"type":"object","properties":{}}')
        ->and($tool->inputSchema['properties']['filters']['properties'])->toBe([]);
});

test('a map of schemas stays a map, an empty default of an object stays an object, and a strict schema too', function () {
    // composed: properties named 0 and 1, which decode as a list, a draft-07 dependencies map, an empty dependentRequired
    // and one whose values stay lists, an object's default
    $json = '{"type":"object","properties":{"0":{"type":"string"},"1":{},"rest":{"type":"object","dependentRequired":{"0":["1"],"1":[]}}},"dependencies":{"0":{}},"dependentRequired":{},"default":{}}';
    $tool = Mcp::tool(['name' => 'pair', 'inputSchema' => mcpJson($json)], fn (string $name, array $arguments): array => []);
    $strict = Mcp::tool(['name' => 'search', 'inputSchema' => mcpJson('{"type":"object","properties":{"filters":{"type":"object","properties":{}}}}')], fn (string $name, array $arguments): array => [], ['strict' => true]);

    expect(json_encode($tool->toArray()['input_schema']))->toBe($json)
        ->and(json_encode(Mcp::tool(['name' => 'list', 'inputSchema' => mcpJson('{"type":"object","properties":{"tags":{"type":"array","default":[]}}}')], fn (string $name, array $arguments): array => [])->toArray()['input_schema']))
        ->toBe('{"type":"object","properties":{"tags":{"type":"array","default":[]}}}')
        ->and(json_encode($strict->toArray()['input_schema']))
        ->toBe('{"type":"object","properties":{"filters":{"type":"object","properties":{},"additionalProperties":false}},"additionalProperties":false}');
});

test('a strict MCP tool goes out with its schema sanitized, as a tool with an input_schema of its own does', function () {
    // composed: the weather tool's location with a minLength the API refuses in strict mode
    $definition = mcpWeatherTool();
    $definition['inputSchema']['properties']['location']['minLength'] = 1;

    $schema = Mcp::tool($definition, fn (string $name, array $arguments): array => [], ['strict' => true])->toArray()['input_schema'];

    expect($schema['properties']['location'])->toBe(['type' => 'string', 'description' => "City name or zip code\n\n{minLength: 1}"])
        ->and($schema['additionalProperties'])->toBeFalse();
});

test('a tool the API cannot take throws as it is built', function (array $definition, array $options, string $message) {
    expect(fn () => Mcp::tool($definition, fn (string $name, array $arguments): array => [], $options))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    // the specification's dotted name, with a composed schema
    'a name with a dot' => [['name' => 'admin.tools.list', 'inputSchema' => ['type' => 'object']], [], "[admin.tools.list] isn't a tool name the API takes"],
    'no name' => [['inputSchema' => ['type' => 'object']], [], "[null] isn't a tool name the API takes"],
    'no input schema' => [['name' => 'get_weather'], [], "The [get_weather] MCP tool's inputSchema is an object schema"],
    'a name option' => [mcpWeatherTool(), ['name' => 'weather'], "The MCP tool's name comes from its definition, not an option."],
    'an input_schema option' => [mcpWeatherTool(), ['input_schema' => ['type' => 'object']], "The MCP tool's input_schema comes from its definition, not an option."],
]);

test('the runner sends each call to the server as Claude made it, and answers with the server\'s content', function () {
    $calls = [];
    $fake = new ClientFake([
        runnerReply([Blocks::toolUse('get_weather', ['location' => 'New York'], 'toolu_01A09q90qw90lq917835lq9')]),
        runnerAnswer(),
    ]);
    $tools = Mcp::tools([mcpWeatherTool()], function (string $name, array $arguments) use (&$calls): array {
        $calls[] = [$name, $arguments];

        return mcpWeatherResult();
    });

    $fake->messages()->toolRunner(runnerParameters(), $tools)->runUntilDone();

    expect($calls)->toBe([['get_weather', ['location' => 'New York']]])
        ->and(runnerSent($fake)[0]['tools'][0]['name'])->toBe('get_weather')
        ->and(runnerSent($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => [[
            'type' => 'tool_result',
            'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
            'content' => [['type' => 'text', 'text' => "Current weather in New York:\nTemperature: 72°F\nConditions: Partly cloudy"]],
        ]]]]);
});

test('Claude\'s input reaches the server as Claude wrote it, its empty objects with it, while the hook gets plain arrays', function (bool $thread, bool $stream, bool $eager) {
    // composed: a value under every shape a schema can declare an object in, and a schema that refers to itself
    $input = '{"filters":{},"rows":[{},{"id":1}],"tags":[],"any":{},"pair":{"0":"a","1":{}},"deep":{"x":{"y":{}}}}';
    $itself = '{"$ref":"#/$defs/Any"}';
    $schema = '{"type":"object","additionalProperties":'.$itself.',"$defs":{"Any":{"anyOf":['.implode(',', [$itself, $itself]).']}}}';
    $reply = CreateResponse::from(EmptyObjects::decode('{"id":"msg_011CgZT9wyRuVTS1vFiVBniU","type":"message","role":"assistant","model":"claude-haiku-4-5","stop_reason":"tool_use","stop_sequence":null,"usage":{"input_tokens":1,"output_tokens":1},"content":[{"type":"tool_use","id":"toolu_01A09q90qw90lq917835lq9","name":"search","input":'.$input.'}]}'), MetaInformation::from([]));
    $fake = new ClientFake($stream ? [CreateStreamedResponse::fake($reply), CreateStreamedResponse::fake(runnerAnswer())] : [$reply, runnerAnswer()]);
    $sent = $hooked = [];
    $tool = Mcp::tool(['name' => 'search', 'inputSchema' => mcpJson($schema)], function (string $name, array $arguments) use (&$sent): array {
        $sent[] = json_encode((object) $arguments);
        // what a client does to its arguments stays out of the history
        $arguments['filters']['changed'] = true;

        return ['content' => []];
    });

    $fake->messages()->toolRunner(runnerParameters(), [$tool], thread: $thread, stream: $stream, runToolsEagerly: $eager)
        ->onToolCall(function (array $call) use (&$hooked): void {
            $hooked[] = $call['input'];
        })
        ->runUntilDone();
    $replayed = array_filter(runnerSent($fake)[1]['messages'], fn (array $message): bool => $message['role'] === 'assistant');

    expect($sent)->toBe([$input])
        ->and($hooked)->toBe([mcpJson($input)])
        ->and(array_map(fn (array $message): string => (string) json_encode($message['content'][0]['input']), array_values($replayed)))->toBe($thread ? [] : [$input]);
})->with(['threaded' => true, 'unthreaded' => false])->with(['not streamed' => [false, false], 'streamed' => [true, false], 'streamed and eager' => [true, true]]);

test('a reply\'s block answered by hand sends its empty objects too, and an input without arguments goes as an object', function () {
    $sent = [];
    $tool = Mcp::tool(['name' => 'search', 'inputSchema' => ['type' => 'object']], function (string $name, array $arguments) use (&$sent): array {
        $sent[] = json_encode((object) $arguments);

        return ['content' => []];
    });
    $block = CreateResponseContent::from(['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'search', 'input' => ['filters' => new ArrayObject, 'tags' => []]]);

    $tool->result($block);
    $tool->result($block->toArray());
    $tool->result(CreateResponseContent::from(['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'search', 'input' => []]));

    expect($sent)->toBe(['{"filters":{},"tags":[]}', '{"filters":{},"tags":[]}', '{}']);
});

test('a prefix tells two servers\' tools of one name apart, each call going by the server\'s own name', function () {
    $called = [];
    $server = function (string $server) use (&$called): Closure {
        return function (string $name) use ($server, &$called): array {
            $called[] = "{$server}: {$name}";

            return mcpWeatherResult();
        };
    };
    // composed: the specification's weather tool, listed by two servers
    $tools = [...Mcp::tools([mcpWeatherTool()], $server('one')), ...Mcp::tools([mcpWeatherTool()], $server('two'), prefix: 'two_')];
    $fake = new ClientFake([
        runnerReply([Blocks::toolUse('two_get_weather', ['location' => 'New York']), Blocks::toolUse('get_weather', ['location' => 'New York'], 'toolu_01A09q90qw90lq917835lq9')]),
        runnerAnswer(),
    ]);
    $fake->messages()->toolRunner(runnerParameters(), $tools)->runUntilDone();

    expect(array_column(runnerSent($fake)[0]['tools'], 'name'))->toBe(['get_weather', 'two_get_weather'])
        ->and($called)->toBe(['two: get_weather', 'one: get_weather'])
        ->and(fn () => Mcp::tool(mcpWeatherTool(), $server('one'), prefix: 'my server.'))->toThrow(InvalidArgumentException::class, "[my server.get_weather] isn't a tool name the API takes")
        ->and(fn () => Mcp::tool(['inputSchema' => ['type' => 'object']], $server('one'), prefix: 'two_'))->toThrow(InvalidArgumentException::class, "[null] isn't a tool name the API takes");
});

test('a server\'s result becomes the tool_result: an error with is_error, structured content as its JSON, none as no content', function (array $result, array $expected) {
    $tool = Mcp::tool(mcpWeatherTool(), fn (string $name, array $arguments): array => $result);

    expect($tool->result(['id' => 'toolu_01A09q90qw90lq917835lq9', 'input' => ['location' => 'New York']]))
        ->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', ...$expected]);
})->with([
    'an error' => [mcpErrorResult(), ['content' => [['type' => 'text', 'text' => 'Invalid departure date: must be in the future. Current date is 08/08/2025.']], 'is_error' => true]],
    // composed: an error without content
    'an error without content' => [['content' => [], 'isError' => true], ['content' => 'MCP tool reported an error', 'is_error' => true]],
    // composed: the specification's structured result without its text copy, which a server may leave out
    'structured content only' => [['content' => [], 'structuredContent' => ['temperature' => 22.5, 'conditions' => 'Partly cloudy', 'humidity' => 65]], ['content' => '{"temperature":22.5,"conditions":"Partly cloudy","humidity":65}']],
    // composed: an empty structured content, and none at all
    'an empty structured content' => [['content' => [], 'structuredContent' => []], ['content' => '{}']],
    'no content' => [['content' => []], []],
]);

test('structured content that is not UTF-8 goes out with U+FFFD', function () {
    // composed: the specification's structured result with a Latin-1 byte
    $tool = Mcp::tool(mcpWeatherTool(), fn (string $name, array $arguments): array => ['content' => [], 'structuredContent' => ['conditions' => "Partly cloudy caf\xE9"]]);

    expect($tool->call(['location' => 'New York']))->toBe("{\"conditions\":\"Partly cloudy caf\u{FFFD}\"}");
});

test('a result without a content list throws', function () {
    // composed: a result of another shape
    $tool = Mcp::tool(mcpWeatherTool(), fn (string $name, array $arguments): array => ['content' => 'Sunny']);

    expect(fn () => $tool->call(['location' => 'New York']))
        ->toThrow(UnsupportedMcpValueException::class, "The [get_weather] MCP tool's result has no content list.");
});

test('content the API cannot take answers Claude with the error, and the run goes on', function () {
    $seen = [];
    $fake = new ClientFake([
        runnerReply([Blocks::toolUse('get_weather', ['location' => 'New York'], 'toolu_01A09q90qw90lq917835lq9')]),
        runnerAnswer(),
    ]);
    $tools = Mcp::tools([mcpWeatherTool()], fn (string $name, array $arguments): array => ['content' => [mcpJson('{"type": "audio", "data": "base64-encoded-audio-data", "mimeType": "audio/wav"}')]]);

    $final = $fake->messages()->toolRunner(runnerParameters(), $tools)
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$seen): void {
            $seen[] = $error;
        })
        ->runUntilDone();

    expect($final->content[0]->text)->toBe('It is 20°C and sunny in Paris, and 15 + 27 is 42.')
        ->and(runnerSent($fake)[1]['messages'][0]['content'][0])->toBe([
            'type' => 'tool_result',
            'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
            'content' => 'Error: Unsupported MCP content type: audio',
            'is_error' => true,
        ])
        ->and($seen[0])->toBeInstanceOf(UnsupportedMcpValueException::class);
});

test('MCP content becomes a content block, its other keys as options', function () {
    expect(Mcp::content(['type' => 'text', 'text' => 'Tool result text'], ['cache_control' => ['type' => 'ephemeral']]))
        ->toBe(['type' => 'text', 'text' => 'Tool result text', 'cache_control' => ['type' => 'ephemeral']])
        ->and(Mcp::content(mcpJson('{"type": "image", "data": "base64-encoded-data", "mimeType": "image/png", "annotations": {"audience": ["user"], "priority": 0.9}}')))
        ->toBe(['type' => 'image', 'source' => ['type' => 'base64', 'data' => 'base64-encoded-data', 'media_type' => 'image/png']])
        ->and(Mcp::content(mcpJson('{"type": "resource", "resource": {"uri": "file:///project/src/main.rs", "mimeType": "text/x-rust", "text": "fn main() {\n    println!(\"Hello world!\");\n}"}, "annotations": {"audience": ["user", "assistant"], "priority": 0.7, "lastModified": "2025-05-03T14:30:00Z"}}'), ['title' => 'main.rs']))
        ->toBe(['type' => 'document', 'source' => ['type' => 'text', 'data' => "fn main() {\n    println!(\"Hello world!\");\n}", 'media_type' => 'text/plain'], 'title' => 'main.rs']);
});

test('content the API cannot take throws', function (array $content, string $message) {
    expect(fn () => Mcp::content($content))->toThrow(UnsupportedMcpValueException::class, $message);
})->with([
    'audio' => [['type' => 'audio', 'data' => 'base64-encoded-audio-data', 'mimeType' => 'audio/wav'], 'Unsupported MCP content type: audio'],
    'a resource link' => [['type' => 'resource_link', 'uri' => 'file:///project/src/main.rs', 'name' => 'main.rs', 'description' => 'Primary application entry point', 'mimeType' => 'text/x-rust'], 'Unsupported MCP content type: resource_link'],
    // composed: the specification's image as an SVG, and its text without a type
    'an image of another type' => [['type' => 'image', 'data' => 'base64-encoded-data', 'mimeType' => 'image/svg+xml'], 'Unsupported image MIME type: image/svg+xml'],
    'no type' => [['text' => 'Tool result text'], 'Unsupported MCP content type: null'],
]);

test('an option cannot replace what the content gives', function (string $key) {
    expect(fn () => Mcp::content(['type' => 'text', 'text' => 'Tool result text'], [$key => 'x']))
        ->toThrow(InvalidArgumentException::class, "A block's {$key} comes from the MCP content, not an option.");
})->with(['type', 'text', 'source']);

test('text that is not UTF-8 goes out with U+FFFD, as the next request is JSON', function () {
    // composed: the specification's text with a Latin-1 byte, as a server in the same process could hand it
    expect(Mcp::content(['type' => 'text', 'text' => "Tool result text caf\xE9"]))->toBe(['type' => 'text', 'text' => "Tool result text caf\u{FFFD}"]);
});

test('an MCP prompt\'s messages become messages', function () {
    $messages = Mcp::messages(mcpCodeReviewPrompt()['messages'], ['cache_control' => ['type' => 'ephemeral']]);

    expect($messages)->toBe([[
        'role' => 'user',
        'content' => [['type' => 'text', 'text' => "Please review this Python code:\ndef hello():\n    print('world')", 'cache_control' => ['type' => 'ephemeral']]],
    ]])
        ->and(Mcp::message(mcpCodeReviewPrompt()['messages'][0]))->toBe(['role' => 'user', 'content' => [['type' => 'text', 'text' => "Please review this Python code:\ndef hello():\n    print('world')"]]])
        ->and(fn () => Mcp::message(['role' => 'user']))->toThrow(UnsupportedMcpValueException::class, 'An MCP prompt message needs its role and content.');
});

// composed past the text case: the specification's main.rs with other types, and made-up URIs, types and blobs
test('a resource becomes a block from its first item of a type the API reads', function (array $contents, array $expected) {
    expect(Mcp::resourceToContent(['contents' => $contents]))->toBe($expected);
})->with([
    'text' => [mcpMainRs()['contents'], ['type' => 'document', 'source' => ['type' => 'text', 'data' => "fn main() {\n    println!(\"Hello world!\");\n}", 'media_type' => 'text/plain']]],
    // composed: blobs (a PDF's first line base64-encoded) and the specification's main.rs, its text base64-encoded with an é
    'a PDF' => [[['uri' => 'file:///path/to/doc.pdf', 'mimeType' => 'application/pdf', 'blob' => 'JVBERi0xLjQK']], ['type' => 'document', 'source' => ['type' => 'base64', 'data' => 'JVBERi0xLjQK', 'media_type' => 'application/pdf']]],
    'an image' => [[['uri' => 'file:///project/logo.png', 'mimeType' => 'image/png', 'blob' => 'base64-encoded-data']], ['type' => 'image', 'source' => ['type' => 'base64', 'data' => 'base64-encoded-data', 'media_type' => 'image/png']]],
    'a text blob' => [[['uri' => 'file:///project/src/main.rs', 'blob' => base64_encode('// café')]], ['type' => 'document', 'source' => ['type' => 'text', 'data' => '// café', 'media_type' => 'text/plain']]],
    'bytes that are not UTF-8' => [[['uri' => 'file:///project/data.txt', 'mimeType' => 'text/plain', 'blob' => base64_encode("caf\xE9")]], ['type' => 'document', 'source' => ['type' => 'text', 'data' => "caf\u{FFFD}", 'media_type' => 'text/plain']]],
    'the first supported item' => [[['uri' => 'file:///project/clip.wav', 'mimeType' => 'audio/wav', 'blob' => 'base64-encoded-audio-data'], ...mcpMainRs()['contents']], ['type' => 'document', 'source' => ['type' => 'text', 'data' => "fn main() {\n    println!(\"Hello world!\");\n}", 'media_type' => 'text/plain']]],
]);

// composed: made-up URIs, types and blobs, as the SDKs' tests have them
test('a resource the API cannot take throws, in the SDKs\' words', function (array $contents, string $message) {
    expect(fn () => Mcp::resourceToContent(['contents' => $contents]))->toThrow(UnsupportedMcpValueException::class, $message);
})->with([
    'no contents' => [[], 'Resource contents array must contain at least one item'],
    'no supported type' => [[['uri' => 'file:///project/clip.wav', 'mimeType' => 'audio/wav', 'blob' => 'base64-encoded-audio-data'], ['uri' => 'file:///project/clip.mp4', 'mimeType' => 'video/mp4', 'blob' => 'base64-encoded-video-data']], 'No supported MIME type found in resource contents. Available: audio/wav, video/mp4'],
    'an image as text' => [[['uri' => 'file:///project/logo.png', 'mimeType' => 'image/png', 'text' => 'not an image']], 'Image resource must have blob data, not text. URI: file:///project/logo.png'],
    'a PDF as text' => [[['uri' => 'file:///path/to/doc.pdf', 'mimeType' => 'application/pdf', 'text' => 'not a PDF']], 'PDF resource must have blob data, not text. URI: file:///path/to/doc.pdf'],
    'a blob that is not base64' => [[['uri' => 'file:///project/src/main.rs', 'mimeType' => 'text/x-rust', 'blob' => '#not base64#']], 'Resource blob is not valid base64. URI: file:///project/src/main.rs'],
    'neither text nor blob' => [[['uri' => 'file:///project/src/main.rs', 'mimeType' => 'text/x-rust']], 'Unsupported resource contents type. URI: file:///project/src/main.rs'],
]);

test('an embedded resource of a type the API cannot read throws', function () {
    // composed: an audio resource
    expect(fn () => Mcp::content(['type' => 'resource', 'resource' => ['uri' => 'file:///project/clip.wav', 'mimeType' => 'audio/wav', 'blob' => 'base64-encoded-audio-data']]))
        ->toThrow(UnsupportedMcpValueException::class, 'Unsupported MIME type "audio/wav" for resource: file:///project/clip.wav');
});

test('an MCP server for the connector gives its mcp_servers entry and its toolset', function () {
    $server = new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp', 'YOUR_TOKEN');

    expect($server->toArray())->toBe(['type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse', 'name' => 'example-mcp', 'authorization_token' => 'YOUR_TOKEN'])
        ->and($server->toolset())->toBe(['type' => 'mcp_toolset', 'mcp_server_name' => 'example-mcp'])
        ->and($server->toolset(['default_config' => ['enabled' => false], 'configs' => ['search_events' => ['enabled' => true], 'create_event' => ['enabled' => true]]]))
        ->toBe(['type' => 'mcp_toolset', 'mcp_server_name' => 'example-mcp', 'default_config' => ['enabled' => false], 'configs' => ['search_events' => ['enabled' => true], 'create_event' => ['enabled' => true]]])
        ->and((new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp'))->toArray())->not->toHaveKey('authorization_token')
        ->and(McpServer::BETA)->toBe('mcp-client-2025-11-20')
        ->and(McpServer::BETA_WITH_IMAGES)->toBe('mcp-client-2026-11-21');
});

test('an MCP server needs an https URL and a name, and its toolset names it', function (Closure $build, string $message) {
    expect($build)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'an http URL' => [fn () => new McpServer('http://localhost:8000/mcp', 'local', 'YOUR_TOKEN'), "The MCP connector reaches a server only at an https:// URL: the [local] server's isn't one."],
    'a blank name' => [fn () => new McpServer('https://example-server.modelcontextprotocol.io/sse', ' '), 'An MCP server for the connector needs a name'],
    'a server name in the toolset' => [fn () => (new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp'))->toolset(['mcp_server_name' => 'other']), "The toolset's mcp_server_name comes from the server, not its configuration."],
    'a type in the toolset' => [fn () => (new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp'))->toolset(['type' => 'url']), "The toolset's type comes from the server, not its configuration."],
]);

test('the token never shows in a dump or a stack trace, and survives a queue', function () {
    $server = new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp', 'YOUR_TOKEN');
    $dumped = (new CliDumper)->dump((new VarCloner)->cloneVar($server), true);
    $queued = unserialize(serialize($server));

    expect(print_r($server, true))->not->toContain('YOUR_TOKEN')
        ->and($dumped)->not->toContain('YOUR_TOKEN')
        ->and(var_export($server, true))->not->toContain('YOUR_TOKEN')
        ->and((new ReflectionParameter([McpServer::class, '__construct'], 'token'))->getAttributes(SensitiveParameter::class))->toHaveCount(1)
        ->and($queued)->toBeInstanceOf(McpServer::class)
        ->and($queued->toArray())->toBe($server->toArray())
        // a blank token, as an empty environment variable gives, is none
        ->and((new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp', ' '))->toArray())->not->toHaveKey('authorization_token')
        ->and(unserialize(serialize(new McpServer('https://example-server.modelcontextprotocol.io/sse', 'example-mcp')))->toArray())->not->toHaveKey('authorization_token');
});

test('a resource becomes a file to upload, named by its URI and typed by its MIME type', function () {
    $file = Mcp::resourceToFile(mcpMainRs());
    // composed: a blob without a type, at a URI without a path
    $blob = Mcp::resourceToFile(['contents' => [['uri' => 'resource://example', 'blob' => base64_encode('%PDF-1.4')]]]);

    expect($file->filename)->toBe('main.rs')
        ->and($file->contentType)->toBe('text/x-rust')
        ->and((string) $file->stream)->toBe("fn main() {\n    println!(\"Hello world!\");\n}")
        ->and($blob->filename)->toBe('file')
        ->and($blob->contentType)->toBeNull()
        ->and((string) $blob->stream)->toBe('%PDF-1.4')
        ->and(fn () => Mcp::resourceToFile(['contents' => []]))->toThrow(UnsupportedMcpValueException::class, 'Resource contents array must contain at least one item')
        ->and(Mcp::resourceToFile(['contents' => ['not an item', ['uri' => 'file:///project/src/main.rs', 'text' => 'fn main() {}']]])->filename)->toBe('main.rs')
        ->and(fn () => Mcp::resourceToFile(['contents' => [['uri' => 'file:///project/src/main.rs', 'blob' => '#not base64#']]]))->toThrow(UnsupportedMcpValueException::class, 'Resource blob is not valid base64. URI: file:///project/src/main.rs');
});

test('an MCP tool becomes an agent\'s, under its own name where the server describes nothing', function () {
    $send = fn (string $name, array $arguments): array => [];
    $tool = fn (array $definition): array => Mcp::tool(['name' => 'search', 'inputSchema' => ['type' => 'object'], ...$definition], $send)->toAgentTool('always_ask');

    expect($tool(['description' => 'Searches the docs.']))->toBe(['type' => 'custom', 'name' => 'search', 'description' => 'Searches the docs.', 'input_schema' => ['type' => 'object'], 'permission_policy' => ['type' => 'always_ask']])
        ->and($tool([])['description'])->toBe('search')
        ->and($tool(['description' => ''])['description'])->toBe('search');
});
