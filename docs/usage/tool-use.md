---
title: Tool Use
weight: 3
---

Tool use (sometimes called "function calling") lets you give Claude a set of custom tools it can call during a conversation. You define the tools, Claude decides when to call them and with what arguments, and your code executes them and sends the results back.

This is how you connect Claude to external data sources, APIs, databases, or any functionality your application provides.

## Defining tools

Tools are defined in the `tools` array. Each tool needs a `name`, `description`, and an `input_schema` that describes the expected arguments using [JSON Schema](https://json-schema.org/):

```php
$response = $client->messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => [
        [
            'name' => 'get_weather',
            'description' => 'Get the current weather in a given location',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'location' => [
                        'type' => 'string',
                        'description' => 'The city and state, e.g. San Francisco, CA',
                    ],
                    'unit' => [
                        'type' => 'string',
                        'enum' => ['celsius', 'fahrenheit'],
                        'description' => 'The unit of temperature',
                    ],
                ],
                'required' => ['location'],
            ],
        ],
    ],
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather like in San Francisco?'],
    ],
]);
```

Write clear descriptions for both the tool and its parameters. Claude uses these descriptions to decide when and how to call each tool.

## Tools from classes and closures

`Anthropic\Tools\Tool` writes the definition for you, from an invokable class or a closure. The parameters become the `input_schema`, the same way a [structured output](./structured-output.md) class's constructor becomes its schema, so the same types, `#[Description]`, `#[Constraints]` and `#[ListOf]` work here.

```php
use Anthropic\Schema\Attributes\Description;
use Anthropic\Tools\Tool;

#[Description('Get the current weather in a given location')]
class GetWeather
{
    public function __invoke(
        #[Description('The city and state, e.g. San Francisco, CA')] string $location,
        // a backed enum of 'celsius' and 'fahrenheit'
        #[Description('The unit of temperature')] ?Unit $unit = null,
    ): string {
        return '15 degrees';
    }
}

$weather = Tool::fromClass(GetWeather::class);

$response = $client->messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => [$weather->toArray()],
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather like in San Francisco?'],
    ],
]);
```

`toArray()` gives the definition above, with `additionalProperties: false` added: the name is the class name in snake case (`get_weather`), the description comes from a `#[Description]` on the class or `__invoke()` (else the class's docblock, then `__invoke()`'s), and `unit` is optional because it's nullable. `Tool::fromClass()` builds a class name with no arguments. Hand it an object when the class needs some, or pass `instance:` to run the calls on another object (a test double, with the class's parameter names) while the definition stays the class's. A closure works the same way, with the name given:

```php
use Anthropic\Schema\Attributes\Constraints;

$forecast = Tool::make(
    'get_forecast',
    fn (string $location, #[Constraints(minimum: 1, maximum: 5)] int $days): array => $forecasts->for($location, $days),
    description: 'Get the daily forecast for a location, for the next few days',
    options: ['strict' => true],
);
```

`options` takes any other key of the definition as it is: `strict`, `cache_control`, `input_examples`, `defer_loading`, `allowed_callers`. A strict tool's schema is sanitized on the way out, as structured output's is: `minimum: 1, maximum: 5` reaches Claude in the description, and the input is still checked against the bounds. An `input_schema` of your own replaces the one from the parameters (sanitized too when the tool is strict), and the handler then gets the input as an array. A name the API won't take (1 to 128 letters, digits, `_` and `-`) throws as the tool is built, and so does an anonymous class without `name:`.

For an agent of [Managed Agents](./managed-agents.md#running-your-own-tools), `toAgentTool()` gives the same tool in the form its `tools` take.

### Answering a call

`result()` runs the tool on a `tool_use` block and gives back its `tool_result`, with the matching `tool_use_id`. The input is checked against the schema first, then each parameter is built as its type says: `unit` arrives as the enum.

```php
$results = [];

foreach ($response->content as $block) {
    if ($weather->handles($block)) {
        $results[] = $weather->result($block);
        // ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees']
    }
}
```

`handles()` matches the block's `name` and only a block without a `toolset_name`, so a computer or browser member with the same name never runs your tool. A string or a list of content blocks the tool returns is the content as it is, `null` sends no content, and anything else goes as its JSON.

To answer with an error Claude can act on, throw `Anthropic\Exceptions\ToolError` with a string, a content block or a list of them. `result()` turns it into a `tool_result` with `is_error: true`. An input that fails the schema does the same, listing what's wrong (`$.location: is required`), so Claude can call again. Any other exception is thrown as it is, since its message can hold what Claude shouldn't see; the [tool runner](#the-tool-runner) answers with it instead.

```php
throw new ToolError('Rate limit exceeded. Retry after 60 seconds.');
```

## The tool runner

`toolRunner()` runs the loop for you: it sends the request, yields each reply, runs the tools Claude calls, and sends their results, until a reply calls none.

```php
use Anthropic\Tools\Tool;

$weather = Tool::make('get_weather', fn (string $location): string => json_encode(['temperature' => '20°C', 'condition' => 'Sunny']), 'Get the current weather in a given location.');
$sum = Tool::make('calculate_sum', fn (float $a, float $b): string => (string) ($a + $b), 'Add two numbers together.');

$parameters = [
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => "What's the weather like in Paris? Also, what's 15 + 27?"]],
];

$runner = $client->messages()->toolRunner($parameters, [$weather, $sum], maxIterations: 10);

foreach ($runner as $message) {
    // each reply: the two tool calls, then the answer
}
```

A runner runs once. For the last reply only, call `runUntilDone()` on a new one instead of iterating:

```php
$final = $client->messages()->toolRunner($parameters, [$weather, $sum])->runUntilDone();
```

Calls Claude makes in parallel get their results in one message, and a call from code execution (a `caller` naming a code execution tool) runs like any other, with the reply's container sent on. A `pause_turn`, or a `compaction` stop from `pause_after_compaction`, goes back as it is so the server carries on; any other stop without tool calls ends the run, a refusal and `max_tokens` included. Thinking blocks go back as they came. `maxIterations` bounds the turns.

The runner works over a [message thread](./threads.md) by default, so each request after the first sends only its new messages. Pass `thread: false` to send the whole history every time, or a thread of your own to run over it (its own `tools` run when you give none; tools you give replace them). `tools` takes `Tool` objects (or anything implementing `Anthropic\Contracts\ToolContract`) and plain definitions (a server tool, say), which are sent but never run. A `ToolContract` whose definition has no name, a toolset's handler, answers the calls its `handles()` accepts.

A tool that throws answers its call with `is_error: true` and `Error: ` plus the exception's message, as the official SDKs' runners do, so don't put a secret in one. The file and line PHP names in a `TypeError`'s message are left out. A `ToolError` sends its own content. A call to a tool the runner doesn't have, or to a computer or browser toolset member with no handler, answers with an error too, its `toolset_name` echoed. `onToolCall()` sees every call, its result and the exception, so you can log or report it:

```php
$runner->onToolCall(function (array $call, array $result, ?Throwable $error) use ($logger): void {
    if ($error !== null) {
        $logger->error("Tool {$call['name']} failed", ['exception' => $error]);
    }
});
```

Between replies you can change what the runner sends:

| Method | What it does |
|--------|--------------|
| `pushMessages(...)` | Appends to the history. Called while handling a reply, it takes that turn over: the runner adds neither the reply nor its tool results, so push both yourself (the results with `cache_control`, say). Called from a tool or an `onToolCall()` callback, it takes nothing over: the message goes right after the turn's results |
| `setMessagesParams($array or fn)` | Changes the parameters: the keys you pass replace the current ones (`null` removes a field, or the tools), `messages` and `max_iterations` included. Called while handling a reply, it takes the turn over as `pushMessages()` does, and the `messages` the closure gets don't hold that reply yet: add the reply and the results yourself, or make the change before the run. A tool that changes a field as it runs takes nothing over; one that gives other `messages` does, and the turn's results go only when those still hold its calls |
| `getParams()` | The parameters as they stand, in the same snake case |
| `addTools(...)`, `removeTools(...)` | Change what Claude may call without touching `tools`, which would miss the prompt cache, through `tool_addition` and `tool_removal` blocks in a `system` message (pass the `inline-tools-2026-09-15` beta) |
| `compactBeforeNextTurn()` | Compacts the conversation once the current turn is done (pass the `compact-2026-09-04` beta): the response is yielded with a `compaction` stop reason and becomes the history. The API compacts nothing on a message thread, so the run goes on without one from there, a thread of your own too. Asked for on the last turn, it runs after it, so `runUntilDone()` then returns the compaction response |

On a thread, `system` and `tools` stay as the first request had them, so `setMessagesParams()` can't change them mid-run (the run stops with a `LogicException`): use `addTools()`, or `thread: false`.

A message a tool pushes, and a tool change, wait a turn when only results may follow the reply: after a call from code execution, or beside a server tool that's still running. A compaction waits for the same. If a call's result is never sent, as when a fallback model takes the reply over, what its tool pushed isn't either. A message still waiting when the run ends stays in the history, for a thread's next turn.

With [Resumable Messages](./resumption.md) on, a turn can stop partway and go on in another request. A client built with `withAutoResume()` finishes each turn before the runner sees it, so a run ends on a reply that still holds a token only when your limit or your check stopped it. If you set `resumption` yourself, the runner goes on from a `pause_turn` with its token, and a reply cut at `max_tokens` or the server timeout ends the run. To go on from there, start a new run over the same thread without messages:

```php
$thread = $client->messages()->thread([...$fields, 'resumption' => ['type' => 'enabled']]);

$reply = $client->messages()->toolRunner(['messages' => [['role' => 'user', 'content' => $question]]], $tools, thread: $thread)->runUntilDone();

if ($thread->isPaused()) {
    $reply = $client->messages()->toolRunner([], $tools, thread: $thread)->runUntilDone();
}
```

It resumes the paused turn first. The calls Claude made before the pause run along with the later ones, each once, and their results go in one message.

A run over a thread of your own that ends in a refusal is taken back whole: the thread's history and fields are what they were before the run, or the refused message would go with every later turn. That includes what you appended to the thread while the run was going, and the turns the run had finished, whose tools did run. When what Claude refused was to go on with a paused turn, that turn goes too. Structured output works inside the runner: put the format in `output_config` and `parse()` the final reply.

A tool that takes minutes needn't hold the run up: it can answer that it's still running and have its result sent later. See [Async Tools](./async-tools.md).

In tests, the fake's queue scripts the replies, and the requests it records show the tool results each turn sent. Queue `CreateStreamedResponse::fake($reply)` for a streamed run.

### Streaming each turn

With `stream: true` the runner yields each turn's stream instead of its reply. Read it like any [stream](./streaming.md): its events, `text()`, `finalMessage()`. Once the loop body is done with a turn, the runner reads whatever is left, runs the tools and sends the next turn:

```php
$runner = $client->messages()->toolRunner($parameters, [$weather, $sum], stream: true);

foreach ($runner as $stream) {
    foreach ($stream->text() as $text) {
        echo $text;
    }
}
```

A streamed reply can change models partway, when Claude refuses and a [fallback model](./messages.md#falling-back-to-another-model) goes on in the same stream. The tool calls before the last `fallback` block are the refused model's. The fallback never read them and makes its own, so the runner doesn't answer them, and leaves them and that model's thinking out of the turn it sends back.

Add `runToolsEagerly: true` to start each tool call while the reply is still streaming, as soon as Claude has moved on from it: when the next block starts, or when the reply stops with `tool_use`. A call never starts before your loop and the stream's callbacks are done with that event. The last call of a reply that `max_tokens` cuts off never starts early, since its input can be incomplete, and once a reply is handed to a [fallback model](./messages.md#falling-back-to-another-model) no call does. A call that did start before a resumable reply stopped isn't run again when a later run goes on with that turn: the thread keeps its result, in its [stored state](./threads.md#storing-a-thread) too.

No call starts early once you take the turn over (`pushMessages()`, `setMessagesParams()`) or stop the run. Leaving the loop closes the stream of the turn it was on, so read what you need of it first. A turn whose stream fails ends the run, even when your loop catches the error. Starting early is optimistic: if the reply changes course, a tool may already have run, and when a fallback model took over, or the reply stopped with `schema_enforcement_failed`, its result isn't sent. Hold the calls that aren't safe to run twice with `deferToolCall()`. They run once the reply is done, and `deferredToolCalls()` lists them so you can ask before the loop goes on:

```php
$runner = $client->messages()->toolRunner($parameters, $tools, stream: true, runToolsEagerly: true);

foreach ($runner as $stream) {
    $stream->onContentBlock(function ($block) use ($runner) {
        if ($block->type === 'tool_use' && $block->name === 'delete_file') {
            $runner->deferToolCall($block);
        }
    });

    $stream->finalMessage();

    if ($runner->deferredToolCalls() !== [] && ! $confirmed) {
        break;
    }
}
```

`generateToolResponse()` gives the user message of `tool_result` blocks that will answer the current reply, in either mode. Each call runs once, whether it started early, ran here or ran in the loop, so you can send the results yourself. It's `null` unless the reply stopped with `tool_use`: a call in a reply cut off at `max_tokens` can be incomplete, and one in a refusal or in output that never matched its schema must not run. So check it first:

```php
foreach ($runner as $reply) {
    $results = $runner->generateToolResponse();

    if ($results !== null) {
        $results['content'][array_key_last($results['content'])]['cache_control'] = ['type' => 'ephemeral'];
        $runner->pushMessages($reply, $results);
    }
}
```

### Tracing a run

`withTracing()` records the run as an `anthropic.messages.tool_runner` span and each tool call as an `anthropic.custom_tool_use {name}` span under it, with the official SDKs' attribute names (`gen_ai.tool.name`, `gen_ai.tool.call.id` and the rest). It needs `open-telemetry/api`, like [`OpenTelemetryMiddleware`](../reference/configuration.md#opentelemetry), whose request spans then nest under the run's:

```php
$runner = $client->messages()->toolRunner($parameters, $tools)->withTracing(conversationId: (string) $ticket->id);
```

It uses the tracer you pass, or the registered tracer provider's. No tool input or result goes on a span. A tool that fails ends its span with `error.type: tool_error` and no message, since an exception's message can carry SQL or other data a trace shouldn't hold.

## The memory tool

The [memory tool](https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool) lets Claude keep notes in files under a virtual `/memories` directory and read them back in later conversations. Claude only asks for the six commands (`view`, `create`, `str_replace`, `insert`, `delete`, `rename`); your application runs them against storage you control. `FilesystemMemoryTool` runs them in a directory and goes into the runner like any tool:

```php
use Anthropic\Tools\Memory\FilesystemMemoryTool;

$memory = new FilesystemMemoryTool(__DIR__.'/storage/memory');

$reply = $client->messages()->toolRunner([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => 'Remember that customer Acme Corp prefers email follow-ups.']],
], [$memory])->runUntilDone();
```

`/memories` is the `memories` directory inside the one you give, created if it's missing (owner-only on Linux and macOS). Give an absolute path: a relative one resolves against the working directory, which under PHP-FPM is your public directory. A blank path is refused. Every path Claude sends is checked first: it has to be `/memories` or start with `/memories/`, `\` counts as a separator too, and a `..` that climbs out or a symlink (or Windows junction) leading outside is refused with an error Claude reads. `/memories` itself can't be deleted or renamed, deleting a link removes the link and never what it leads to, and a listing never follows a link to a directory. An edit goes to a temporary file renamed into place, so a crash leaves the old text or the new, and a create that fails leaves no file. `view` shows a `.png` or `.jpg` as an image, as Claude's tool description says it will, and at most 16,000 characters of a text file: whole lines, then a line that tells Claude where to read on with `view_range` (a single line longer than that is shown whole). The answers use the docs' wording, such as `File created successfully at: /memories/notes.txt` or `Error: The path /memories/x.txt does not exist`, and the refusals go back with `is_error: true` as `ToolError`s, so the runner's `onToolCall()` gets no exception for them.

To keep the notes somewhere else, extend `StoredMemoryTool` and implement its seven storage operations (`kind()`, `read()`, `write()`, `createFile()`, `remove()`, `move()`, and `children()`, which gives each entry's kind, size and whether it's a link in one call, so a listing on a remote store makes one request per directory). The commands, their texts and the path checks come with it. To run the commands yourself, against a database say, extend `MemoryTool` and implement `view()`, `create()`, `strReplace()`, `insert()`, `delete()` and `rename()`, throwing a `ToolError` with the text Claude should read. Extra definition keys, such as `cache_control`, go in the constructor's `$options`.

## Running computer and browser toolsets

The [computer](https://platform.claude.com/docs/en/agents-and-tools/tool-use/computer-use-tool) and [browser](https://platform.claude.com/docs/en/agents-and-tools/tool-use/browser-use-tool) toolsets are one `tools` entry each, and Claude calls their members (`screenshot`, `left_click`, `navigate` ...) with `toolset_name` set to `computer` or `browser`. Extend `ComputerToolset` or `BrowserToolset`, override the members your machine or browser can run, and give it to the runner:

```php
use Anthropic\Tools\Toolsets\ComputerToolset;
use Anthropic\Tools\Toolsets\Screenshot;
use Anthropic\Tools\Toolsets\ToolsetCall;

class Desktop extends ComputerToolset
{
    public function __construct(private Display $display)
    {
        parent::__construct();
    }

    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        return new Screenshot(base64_encode($this->display->capture()));
    }

    protected function leftClick(ToolsetCall $call, array $input): ?string
    {
        // the coordinate is optional: without one, Claude clicks where the cursor is
        $this->display->click(...$input['coordinate'] ?? $this->display->cursor());

        return null;
    }
}

$reply = $client->messages()->toolRunner($parameters, [new Desktop($display)])->runUntilDone();
```

A member you don't override is sent to Claude as turned off, so it's never called. Each answer goes back with `toolset_name`: a click answers `Clicked.`, a screenshot as an image block, a browser call with the tabs in a `browser_state` block that `browserState()` (yours to write) reports after every call. Throw a `ToolError` to answer with an error Claude can act on, such as `Error: Failed to capture screenshot. Display may be locked or unavailable.`. A toolset runs its calls in Claude's order, and once one fails, the rest of that toolset's calls in the turn answer without running: `Not executed: an earlier action in this turn failed.` for the browser, `Not executed: an earlier computer action in this turn failed.` for the computer. In a streamed run with `runToolsEagerly`, a toolset's call starts while the reply streams only while none of that toolset's earlier calls was held or failed, so `confirm` can be asked mid-stream.

Three hooks guard what runs, before a member does:

- `confirm` (`fn (ToolsetCall $call): bool`) is asked before every call, and only `true` lets it run. For a browser call, `$call->tabUrl` and `$call->tabId` are the tab the call names (its `tab_id`), else the active one. It's required while a member that types (`type`, `key`, `hold_key` on the computer) or runs code or uploads (`javascript_exec`, `file_upload` on the browser, both off until `configs` turns them on) is served.
- `urlPolicy` (`fn (ToolsetCall $call, string $url)`) gets each URL `navigate` goes to, as Claude wrote it. Return nothing to allow it, throw a `ToolError` to refuse. Any other exception refuses it too, without its message, which could hold the URL. Without a policy no URL is checked, so `file:` and `javascript:` URLs reach your driver.
- `filePolicy` decides what `file_upload` may send. Without one, every upload is refused; `new LocalFilePolicy([$uploads])` allows only files inside the directories you name, and the driver gets each path resolved, symlinks followed.

A `null` `confirm` or `urlPolicy` is one that isn't set, so a policy read from a missing config key guards nothing. This `urlPolicy` lets only web addresses through. It asks for the whole URL, because one written without a scheme can still be a `javascript:` URL to a browser:

```php
use Anthropic\Exceptions\ToolError;
use Anthropic\Tools\Toolsets\ToolsetCall;

$urlPolicy = function (ToolsetCall $call, string $url): void {
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

    if (! in_array($scheme, ['http', 'https'], true)) {
        throw new ToolError('Error: Navigation refused. Give the whole URL, starting with https:// or http://.');
    }
};
```

The policy sees only what Claude passes to `navigate`. A link Claude clicks, a redirect and a script on the page can all take the browser elsewhere, so limit the hosts it can reach at the network layer too, as the browser tool page advises.

A `browser_state` block lists at most 100 tabs and 200 changes, the API's limits. The active tab is always listed, and the changes past 200 go with the next answer. A tab opened while more than 100 are open is reported once it's among the ones listed.

`configs` turns members on or off (`['zoom' => ['enabled' => false]]`), and `toolConfigs` adds `cache_control` to the entry. A setup mistake, such as a `confirm` a toolset needs and lacks, or a `browserState()` that throws, is a `ToolsetException`, which stops the run. A toolset can't be added or removed mid-run with `addTools()`; give it in the runner's tools.

## Tools from an MCP server

An [MCP](https://modelcontextprotocol.io) server lists its tools with `tools/list` and runs one with `tools/call`. `Mcp::tools()` turns the listed tools into tools for the runner, and sends each call Claude makes through a closure you write around your MCP client:

```php
use Anthropic\Tools\Mcp\Mcp;

// $listed is the server's tools/list result, decoded into arrays; the closure returns the tools/call result the same way
$tools = Mcp::tools($listed['tools'], fn (string $name, array $arguments): array => $mcp->callTool($name, (object) $arguments));

$reply = $client->messages()->toolRunner($parameters, $tools)->runUntilDone();
```

Each tool goes to Claude with the server's name, description and `inputSchema`. Decoding JSON into arrays turns an empty object into `[]`, so the schema goes out with `{}` back wherever JSON Schema takes an object. The third argument takes the definition's other keys for every tool (`defer_loading`, `strict`, which sanitizes the schema as it does for any tool). A `cache_control` breakpoint belongs on the last tool only, since a request takes four: build that one with `Mcp::tool()` and the option.

Claude's input goes to the server unchecked, since the server checks its own. It reaches the closure decoded into arrays, each empty object in it an `ArrayObject`, which encodes as `{}` again. Send it as a JSON object, `(object) $arguments`, since a call without arguments is `[]`. To answer a call yourself, pass the reply's block to `$tool->result($block)`: `$block->input` holds plain arrays, where `{}` and `[]` are the same. To log or guard the calls, wrap the closure rather than the tool, since the runner gives a `ToolContract` of your own plain arrays. An exception from the closure reaches Claude as `Error: <message>` (a `ToolError` as its own content), so rethrow a client failure whose message names the server's URL as a `ToolError` with a text that doesn't.

The server's result becomes the `tool_result`:

- Text, images (JPEG, PNG, GIF or WebP) and embedded resources become content blocks.
- `structuredContent` goes as its JSON when there's no other content.
- `isError: true` becomes an error result with the server's blocks, `MCP tool reported an error` when it sent none.
- Audio and resource links throw an `UnsupportedMcpValueException`, which the runner answers as `Error: Unsupported MCP content type: audio`.

A tool whose name the API can't take (`weather.get`, with its dot) throws as it's built, so leave it out of the list you pass.

The API refuses a request with two tools of one name, which two servers can easily have. Give one of them a prefix, and Claude calls `gitlab_search` while the closure still gets the server's own `search`:

```php
$tools = [
    ...Mcp::tools($github['tools'], $callGitHub),
    ...Mcp::tools($gitlab['tools'], $callGitLab, prefix: 'gitlab_'),
];
```

Prompts and resources convert the same way, following the official SDKs' rules and error texts:

```php
// a prompts/get result's messages
$messages = Mcp::messages($prompt['messages']);

// a resources/read result: an image, a PDF, or text (text/*, or no type) as a document
$block = Mcp::resourceToContent($resource, ['cache_control' => ['type' => 'ephemeral']]);
```

`Mcp::content()` converts one content item, `Mcp::message()` one message, and `Mcp::resourceToFile()` a resource into an `Upload` for `files()->upload()`, named by its URI. To let the API call a public MCP server itself, with no client in your code, use the [MCP connector](./server-tools.md#mcp-connector).

## Reading tool calls

When Claude decides to use a tool, the response contains `tool_use` content blocks alongside any text:

```php
// Claude often explains what it's about to do
$response->content[0]->type; // 'text'
$response->content[0]->text; // 'I'll check the weather in San Francisco for you.'

// Then the tool call itself
$response->content[1]->type;              // 'tool_use'
$response->content[1]->id;                // 'toolu_01RnYGkgJusAzXvcySfZ2Dq7'
$response->content[1]->name;              // 'get_weather'
$response->content[1]->input['location']; // 'San Francisco, CA'
$response->content[1]->input['unit'];     // 'fahrenheit'
```

The `stop_reason` will be `'tool_use'` instead of `'end_turn'` when Claude wants to call a tool:

```php
$response->stop_reason; // 'tool_use'
```

### Who invoked the tool

Every `tool_use` block also carries a `caller` object that says whether Claude asked for the tool directly or called it from code it runs in the code execution sandbox ([programmatic tool calling](./server-tools.md#calling-your-tools-from-code-execution)):

```php
$block = $response->content[1];

$block->caller->type;    // 'direct' for normal tool calls
$block->caller->tool_id; // null when type is 'direct'
```

For a call made from code, `caller->type` is `code_execution_20260120` and `caller->tool_id` is the `id` of the code execution block that made it. Run it like any other call: the sandbox is paused until your result arrives, and it gives up after about four minutes. Only the answer differs, as the [server tools page](./server-tools.md#calling-your-tools-from-code-execution) explains.

## Sending tool results back

After executing the tool, you send the result back to Claude in a `tool_result` content block. Include the full conversation history so Claude has context:

```php
// 1. First request: Claude asks to call a tool
$response = $client->messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => $tools, // same tools array as before
    'messages' => [
        ['role' => 'user', 'content' => 'What is the weather like in San Francisco?'],
    ],
]);

// 2. Your code executes the tool, found by its type: text or thinking can come before it
$toolUse = array_values(array_filter($response->content, fn ($block) => $block->type === 'tool_use'))[0];
$weatherData = getWeather($toolUse->input['location'], $toolUse->input['unit'] ?? 'fahrenheit');

// 3. Second request: send the result back
$followUp = $client->messages()->create([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'tools' => $tools,
    'messages' => [
        // Original user message
        ['role' => 'user', 'content' => 'What is the weather like in San Francisco?'],
        // Claude's response (including the tool call)
        ['role' => 'assistant', 'content' => $response->toArray()['content']],
        // Your tool result
        [
            'role' => 'user',
            'content' => [
                [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUse->id,
                    'content' => json_encode($weatherData),
                ],
            ],
        ],
    ],
]);

// Claude now responds with the weather information in natural language
foreach ($followUp->content as $block) {
    if ($block->type === 'text') {
        echo $block->text;
    }
}
// "The current weather in San Francisco is 65°F (18°C) with partly cloudy skies."
```

The `tool_use_id` in the result must match the `id` from Claude's tool call. This links the result to the correct tool invocation.

## Multiple tool calls

Claude can call multiple tools in a single response. When it does, the content array contains multiple `tool_use` blocks:

```php
foreach ($response->content as $block) {
    if ($block->type === 'tool_use') {
        // Execute each tool and collect results
        $results[] = [
            'type' => 'tool_result',
            'tool_use_id' => $block->id,
            'content' => executeMyTool($block->name, $block->input),
        ];
    }
}
```

Send all results back in a single message.

## Computer and browser toolsets

To run them with the tool runner, extend `ComputerToolset` or `BrowserToolset`: see [Running computer and browser toolsets](#running-computer-and-browser-toolsets).

Computer use and browser use come as toolsets: one entry in `tools` gives Claude a family of member tools (`screenshot`, `left_click`, `navigate`, `read_page` and so on), which your code carries out. Neither needs a beta header:

```php
$response = $client->messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 4096,
    'tools' => [
        ['type' => 'computer_toolset_20260801'],
        ['type' => 'browser_toolset_20260801'],
    ],
    'messages' => [
        ['role' => 'user', 'content' => 'Find a picture of a cat.'],
    ],
]);
```

`configs` turns members on or off (`'configs' => ['zoom' => ['enabled' => false]]`). Claude 5.2 and later models take computer use only through `computer_toolset_20260801` on the Claude API; older models such as Opus 4.6 and Sonnet 4.6 use `computer_20251124` with the `computer-use-2025-11-24` beta.

A call to a member tool has its toolset's name in `toolset_name`:

```php
$response->content[1]->type;                // 'tool_use'
$response->content[1]->name;                // 'left_click'
$response->content[1]->toolset_name;        // 'computer'
$response->content[1]->input['coordinate']; // [512, 742]
```

Dispatch on the pair of `toolset_name` and `name`, never on `name` alone: a custom tool in the same request can share a member's name, `screenshot` exists in both toolsets, and a later toolset version can add members. A custom tool's call has `toolset_name` set to `null`. Every result for a member tool must echo the same `toolset_name`, and only member results carry it; the API rejects a result that leaves it out or names another toolset:

```php
foreach ($response->content as $block) {
    if ($block->type !== 'tool_use') {
        continue;
    }

    $result = match ($block->toolset_name) {
        'computer' => $computer->run($block->name, $block->input),
        'browser' => $browser->run($block->name, $block->input),
        null => executeMyTool($block->name, $block->input),
    };

    $results[] = array_filter([
        'type' => 'tool_result',
        'tool_use_id' => $block->id,
        'toolset_name' => $block->toolset_name,
        'content' => $result,
    ], fn ($value) => $value !== null);
}
```

A computer member's result can hold only `text` and `image` blocks. A browser member's can also hold a `browser_state` block, and the tab tools answer with exactly one `browser_state` block.

## Error results

If a tool execution fails, you can tell Claude by setting `is_error` to `true`:

```php
[
    'type' => 'tool_result',
    'tool_use_id' => $toolCallId,
    'is_error' => true,
    'content' => 'Location not found. Please check the city name.',
]
```

Claude will typically apologize and either try again with different arguments or ask the user for clarification. A tool built with `Tool` does this when it throws a `ToolError` (see [answering a call](#answering-a-call)).

## Strict schema validation

Add `'strict' => true` to a tool definition to hold Claude's tool calls to your schema:

```php
[
    'name' => 'get_weather',
    'description' => 'Get the current weather in a given location',
    'strict' => true,
    'input_schema' => [
        'type' => 'object',
        'properties' => [
            'location' => ['type' => 'string'],
        ],
        'required' => ['location'],
    ],
]
```

Without `strict`, Claude usually follows the schema but might occasionally produce unexpected fields or types. With it, a call that reaches you matches the schema. On models later than Claude 5.5, Claude can fail to match it: the reply then stops with `schema_enforcement_failed`, without the failed call and those after it. An earlier call can still be in there, so run tools only when `stop_reason` is `tool_use`, and send the request again, as [structured output](./structured-output.md#when-the-output-never-matches) does. The tool runner ends its run on such a reply and runs none of its calls. On a [message thread](./threads.md), which the runner uses by default, a stream that had already sent part of a strict call ends with an `error` event instead, and on Amazon Bedrock the API answers with a 400, or with an error on a stream: both throw.

Up to Claude 5.5, a request takes at most 20 strict tools, 24 optional parameters and 16 parameters with a union type (`anyOf` or a type list), counted across every strict tool and structured output schema in it. A nullable or defaulted parameter of a `Tool` counts as optional. Later models take 256 strict tools and have no other fixed limit, though a very complex schema is still refused.

## Controlling tool use

You can influence when Claude uses tools with the `tool_choice` parameter:

```php
// Force Claude to use a specific tool
$response = $client->messages()->create([
    'model' => 'claude-sonnet-4-6',
    'max_tokens' => 1024,
    'tools' => $tools,
    'tool_choice' => ['type' => 'tool', 'name' => 'get_weather'],
    'messages' => $messages,
]);

// Force Claude to use at least one tool (any tool)
'tool_choice' => ['type' => 'any']

// Let Claude decide (default behavior)
'tool_choice' => ['type' => 'auto']

// Prevent Claude from using any tools
'tool_choice' => ['type' => 'none']
```

Forcing a tool doesn't work everywhere. Every Fable, Mythos, Opus and Sonnet model from Claude 5.1 on returns a 400 for `any` and `tool`; use `auto` with [strict tool use](#strict-schema-validation) or structured outputs there. Budget-based [thinking](./thinking.md#budget-based-thinking) (`'type' => 'enabled'`) also supports only `auto` and `none`. Where forcing is accepted, the response starts with the `tool_use` block and has no `thinking` block.

## Streaming with tool use

Tool calls also work with streaming. See [Streaming](./streaming.md) for how tool input arrives as `input_json_delta` events.

---

For all tool definition options, tool choice behavior, and advanced patterns, see the [Tool use guide](https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview) on the Anthropic docs.
