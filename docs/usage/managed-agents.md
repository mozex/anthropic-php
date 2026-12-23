---
title: Managed Agents
weight: 10
---

With the Messages API you run the loop: you send a request, run the tools Claude asks for and send the results back. With [Claude Managed Agents](https://platform.claude.com/docs/en/managed-agents/overview) Anthropic runs it, along with a Linux sandbox where Claude can execute commands, edit files and search the web. You work with three things:

- an **agent**: the model, the system prompt and the tools, stored once and versioned
- an **environment**: how the sandbox is set up, such as its packages and the hosts it can reach
- a **session**: one agent at work in one environment, with its own sandbox and history

It's in beta, and `$client->agents()`, `$client->environments()` and `$client->sessions()` send the `managed-agents-2026-04-01` header for you. A session is billed for its tokens at the usual rates, its web searches, and $0.08 for each hour it's running.

## Creating an agent

```php
$agent = $client->agents()->create([
    'name' => 'Coding Assistant',
    'model' => 'claude-opus-5-6',
    'system' => 'You are a helpful coding agent.',
    'tools' => [
        ['type' => 'agent_toolset_20260401'],
    ],
]);

$agent->id;            // 'agent_01HqR2k7vXbZ9mNpL3wYcT8f'
$agent->version;       // 1
$agent->model->id;     // 'claude-opus-5-6'
$agent->model->effort; // 'medium'
```

`agent_toolset_20260401` is the built-in set: `bash`, `read`, `write`, `edit`, `glob`, `grep`, `web_search` and `web_fetch`. Beside it, `tools` takes `mcp_toolset` entries for the servers in `mcp_servers`, and tools your own code answers:

```php
$agent = $client->agents()->create([
    'name' => 'Support',
    'model' => ['id' => 'claude-opus-5-6', 'effort' => 'high'],
    'tools' => [
        ['type' => 'agent_toolset_20260401'],
        [
            'type' => 'custom',
            'name' => 'find_order',
            'description' => 'Finds an order by its number.',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['number' => ['type' => 'string']],
                'required' => ['number'],
            ],
            'permission_policy' => ['type' => 'always_ask'],
        ],
    ],
]);
```

A [`Tool`](#running-your-own-tools) you've defined gives this array with `toAgentTool()`. A custom tool takes only those five keys. The API refuses `strict` and `cache_control`, which the Messages API takes, and a schema with a `$ref`. `permission_policy` says who decides on a call: `always_allow` (the default for custom tools and the built-in set), `always_ask` (you confirm each one, the default for an `mcp_toolset`) or `auto` (Anthropic checks each call: it allows it, denies one it judges high-risk, or asks you when it can't tell). A toolset takes its policy in `default_config`.

Create an agent once, keep its ID, and start every session with it.

## Updating an agent

An update that changes something makes a new version. A field you leave out stays, and `null` clears one:

```php
$updated = $client->agents()->update($agent->id, [
    'system' => 'You are a helpful coding agent. Always write tests.',
    'description' => null,
    'metadata' => ['team' => null], // removes that key and keeps the others
    'version' => $agent->version,
]);

$updated->version; // 2
```

With `version`, the update goes through only if the agent is still at the version you read. If someone changed it since, the API answers with a 409, which the client throws as a `ConflictException`. Without it, the last write wins.

`tools`, `mcp_servers` and `skills` are replaced whole, so change the list you read and send all of it back:

```php
$tools = $agent->tools;
$tools[] = ['type' => 'mcp_toolset', 'mcp_server_name' => 'github'];

$client->agents()->update($agent->id, [
    'tools' => $tools,
    'mcp_servers' => [['type' => 'url', 'name' => 'github', 'url' => 'https://mcp.example.com/github']],
]);
```

Keep each custom tool's `permission_policy` in the list: a tool sent without one goes back to `always_allow`. `model` is replaced whole too, except that `effort` stays when the model does. A `multiagent` block of the `multiagent_20261001` type merges into the stored one, so turn a part of it off with `['type' => 'disabled']`.

```php
// every version, page by page
foreach ($client->agents()->versions()->iterate($agent->id) as $version) {
    $version->version;
    $version->updatedAt;
}

$client->agents()->retrieve($agent->id, ['version' => 1]);

// no new session can use it, and those running go on; there's no way back, and no delete
$client->agents()->archive($agent->id);
```

## Environments

```php
$environment = $client->environments()->create([
    'name' => 'data-analysis',
    'config' => [
        'type' => 'cloud',
        'networking' => [
            'type' => 'limited',
            'allowed_hosts' => ['api.example.com'],
            'allow_package_managers' => true,
        ],
        'packages' => [
            'pip' => ['pandas', 'numpy'],
            'npm' => ['express@4.18.0'],
        ],
    ],
]);

$environment->id;                                     // 'env_011CZkZ9X2dpNyB7HsEFoRfW'
$environment->config['networking']['allowed_hosts']; // ['api.example.com']
```

`limited` networking reaches only the hosts you list, and `web_search` and `web_fetch` keep to them as well. `packages` needs `allow_package_managers` there, which also opens the public registries and code hosts, such as npm, PyPI and GitHub. An environment created without `networking` is `unrestricted`. A prompt injection in something the agent reads can send your data to any host the sandbox reaches, so list the few it needs when that input isn't yours. `['type' => 'self_hosted']` runs the tools on [your own machines](https://platform.claude.com/docs/en/managed-agents/self-hosted-sandboxes) instead.

Many sessions can share an environment, and each one still gets a sandbox of its own. `update()` keeps what you leave out, `archive()` stops new sessions from using the environment, and `delete()` removes it. Environments have no versions.

## Starting a session

```php
$session = $client->sessions()->create([
    'agent' => $agent->id,
    'environment_id' => $environment->id,
    'title' => 'Order #1234 inquiry',
    'initial_events' => [
        [
            'type' => 'user.message',
            'content' => [['type' => 'text', 'text' => 'Where is my order #1234?']],
        ],
    ],
]);

$session->id;     // 'sesn_011CZkZAtmR3yMPDzynEDxu7'
$session->status; // 'running'
```

Without `initial_events` the session is created `idle` and waits for its first message. An agent's ID stands for its latest version. To choose one, or to change the agent for this session alone:

```php
'agent' => ['type' => 'agent', 'id' => $agent->id, 'version' => 1],

// replaces the model and clears the system prompt, here only
'agent' => [
    'type' => 'agent_with_overrides',
    'id' => $agent->id,
    'model' => ['id' => 'claude-sonnet-5-6'],
    'system' => null,
],
```

`$session->agent` is the agent as this session runs it, overrides included.

| `status` | Meaning |
|----------|---------|
| `idle` | It waits for you: a message, a tool's result or a confirmation |
| `running` | The agent is working |
| `rescheduling` | Something failed for a moment, and it's trying again |
| `terminated` | It ended with an error it can't recover from, or you archived it |

A session that finishes its work goes `idle`, so you can [send it another message](#talking-to-a-session) days later. Its sandbox is kept for 30 days from its creation; after that a new message starts in an empty one, with the conversation intact.

### Setting a budget

```php
$session = $client->sessions()->create([
    'agent' => $agent->id,
    'environment_id' => $environment->id,
    'budget' => [
        'type' => 'limit',
        'max_list_cost' => ['amount' => '125', 'currency' => 'USD'], // $1.25
    ],
]);

$session->budget->maxListCost->amount; // '125'
```

At the budget the session goes idle, and only raising or removing it (`update($id, ['budget' => null])`) lets it go on. You can't add one to a session created without it. Amounts are whole cents as text, so keep them as strings.

### Reading what it used

```php
$session = $client->sessions()->retrieve($session->id);

$session->usage->inputTokens;                          // uncached ones only
$session->usage->outputTokens;
$session->usage->cacheReadInputTokens;
$session->usage->serverToolUse?->webSearchRequests;
$session->usage->activeSeconds;                        // 342.5
$session->usage->listCost?->amount;                    // '187', all of it at list prices
```

## Talking to a session

`events()->follow()` sends a message and gives you what happens next, one event at a time:

```php
use Anthropic\Responses\Sessions\SessionPreviews;

$previews = new SessionPreviews;

$events = $client->sessions()->events()->follow(
    $session->id,
    ['event_deltas' => ['agent.message']],
    send: [['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'Summarize the repo README']]]],
);

foreach ($events as $event) {
    $previews->add($event);

    match ($event->type) {
        'event_delta' => render($event->eventId, $previews->text($event->eventId)), // the text so far
        'agent.message' => render($event->id, $event->text()),                      // the whole message
        'agent.tool_use' => render($event->id, "Running {$event->name}..."),
        'session.error' => error_log($event->error['message']),
        default => null,
    };

    if ($event->type === 'session.status_idle') {
        break;
    }
}

$event->stopReason; // 'end_turn'
```

A session can work for an hour, and a connection can drop at any time. When one does, `follow()` opens another, reads the history for what it missed and goes on, so each event reaches you once. It waits a second before the first new connection and up to 10 between later ones, or for as long as the API asks. A stream that stays silent for twice your [timeout](../reference/configuration.md#timeout-configuration) counts as dropped too, since the API sends nothing while a session is quiet.

Your message comes first in the loop, with a null `processedAt` until the agent takes it, and again once it has. `follow()` sends it once, whatever your `max_retries` is. If that fails, it throws rather than try again, because the message may have arrived. Only a [rate limit](../reference/error-handling.md#rate-limit-errors)'s 429, which says it didn't, is waited out.

Without `send`, the loop starts with the session's whole history and then goes on live. That's what a page that opens an existing session needs. Keep the IDs of the events you've stored and skip those.

The loop ends by itself when the session is archived, deleted or `terminated`. An idle session is only waiting, so leave the loop at the `session.status_idle` you're after:

| `stopReason` | What the session waits for |
|--------------|----------------------------|
| `end_turn` | Your next message. The agent finished, or you interrupted it |
| `requires_action` | An answer to the tool calls in `$event->callsToAnswer()`, which a [tool runner](#running-your-own-tools) gives |
| `budget_reached` | A higher budget, or none (`['budget' => null]`) |
| `retries_exhausted` | A new message, after an error that wouldn't go away. The `session.error` before it says which |
| `refusal` | A new message. `$event->stopDetails` has the reason |

If the session was still working when you sent the message, the first idle can belong to the turn before. Wait until your message has its `processedAt`, then take the next idle.

### Previews

By default an answer arrives as one `agent.message` when it's finished. `event_deltas` adds the text as it's written, and `SessionPreviews` puts the pieces together. `text($eventId)` gives one message so far and `all()` every open one. A preview goes away when its message arrives, or when the request behind it fails, so a view that draws `all()` after each event never shows a dead one.

Under load the API can stop sending pieces partway, so a preview may stop early. Store the message, not the preview.

A stream has no previews of an answer that was already under way when it opened. If you call `send()` first and `follow()` after it, you'll usually miss the first one, so pass the message to `follow()`.

### The events

Every event is a `SessionEvent`. `type` says what happened, and a property its type doesn't have is `null`. These are the ones you'll use most:

| `type` | Properties |
|--------|------------|
| `agent.message` | `text()`, `content` |
| `agent.tool_use`, `agent.mcp_tool_use`, `agent.custom_tool_use` | `name`, `input`, `evaluatedPermission`, `mcpServerName`; `isToolCall()` is true for all three |
| `agent.tool_result`, `agent.mcp_tool_result` | `toolUseId` or `mcpToolUseId`, `text()`, `isError` |
| `session.status_idle` | `stopReason`, `callsToAnswer()` |
| `session.error` | `error`, with its `type`, `message` and `retry_status` |
| `session.usage` | `usage`, `budget` |
| `span.model_request_end` | `modelUsage` |

The [reference](https://platform.claude.com/docs/en/managed-agents/reference#event-types) lists all of them, and an event of a type added later works the same way. `toArray()` has everything the API sent.

### Interrupting

An interrupt stops the agent where it is, and a message sent with it gives the agent something else to do:

```php
$client->sessions()->events()->send($session->id, ['events' => [
    ['type' => 'user.interrupt'],
    ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'Instead, focus on fixing the bug in line 42.']]],
]]);
```

The interrupted turn ends with a `session.status_idle` of its own, whose `stopReason` is `end_turn` as well, before the next one starts.

### Reading the history

```php
foreach ($client->sessions()->events()->iterate($session->id, ['types' => ['user.message', 'agent.message']]) as $event) {
    echo "{$event->type}: {$event->text()}\n";
}
```

`types` and `created_at` narrow it down, and `'order' => 'desc'` starts with the newest. A page holds up to 1,000 events.

`events()->stream()` is the bare connection, for code that reconnects in its own way. It has only what happens after it opens, so open it before you send. It ends when the connection does, and throws an `ErrorException` for an error the API sends on it.

## Running your own tools

The calls of a custom tool come to your code, and the agent waits until it has the result. Define the tool once, and give it to both the agent and a runner:

```php
use Anthropic\Tools\Tool;

$findOrder = Tool::make(
    'find_order',
    fn (string $number): string => $orders->find($number)->status,
    'Finds an order by its number and gives its status.',
);

$agent = $client->agents()->create([
    'name' => 'Support',
    'model' => 'claude-opus-5-6',
    'tools' => [$findOrder->toAgentTool()],
]);
```

Any [tool from a class or a closure](./tool-use.md#tools-from-classes-and-closures) works, and one [from an MCP server](./tool-use.md#tools-from-an-mcp-server) too. `toAgentTool()` leaves out the options an agent's tool can't have, and throws for a tool without a description, which the API requires. `toAgentTool('always_ask')` sets the permission policy.

Then send the session its message and loop over `toolRunner()`:

```php
$events = $client->sessions()->events();

$events->send($session->id, ['events' => [
    ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'Where is order 1234?']]],
]]);

$runner = $events->toolRunner($session->id, [$findOrder]);

foreach ($runner as $call) {
    echo "{$call->event->name}: {$call->outcome}\n"; // 'find_order: answered'
}

$runner->endedBy();    // 'idle'
$runner->stopReason(); // 'end_turn'
```

It runs each call the session waits for and sends the result. Then it looks at the session again, every second at first and every 5 seconds once it has been quiet for a while, until there's nothing left to do. An exception in a tool reaches the agent as an error with its message, and so does a [`ToolError`](./tool-use.md#error-results), whose text you choose. `onToolCall()` gets every call with its result and the exception, as it does on the [Messages runner](./tool-use.md#the-tool-runner). If you don't need the calls one by one, `runUntilDone()` runs the loop and returns what `endedBy()` says:

| `endedBy()` | What happened |
|-------------|---------------|
| `idle` | The agent's turn ended. `stopReason()` says why, as in the table [above](#talking-to-a-session) |
| `requires_action` | Every call left waits for someone else. `waiting()` has them |
| `terminated` | The session failed, or was archived or deleted |
| `timeout` | The `timeout` you gave it passed |

`outcome` is `answered` for a call that got its result. A call it can't answer comes as `waiting`, once. `$call->needsConfirmation()` is true for one that needs a person, and false for one whose tool the runner doesn't have, so a call that a person allowed can come a second time. If the agent seems stuck, check for a `waiting` call whose name doesn't match your tool's.

### Calls that need a person

A call whose `evaluatedPermission` is `ask` never runs until someone allows it. `confirm` gets each one, those of built-in and MCP tools included:

```php
$runner = $events->toolRunner($session->id, [$findOrder, $refund], confirm: fn ($call) => match (true) {
    $call->name !== 'refund' => false,               // deny
    $call->input['amount'] > 100 => 'Over the limit.', // deny, and tell the agent why
    default => true,                                 // allow
});
```

Return `null` while nobody has decided. The runner asks again each time it looks, so `confirm` can read the answer from your database. By default it ends when only such calls are left. `wait: 600` keeps it there for 10 minutes more. Someone can also answer from another process, by sending the decision itself:

```php
$events->send($sessionId, ['events' => [
    ['type' => 'user.tool_confirmation', 'tool_use_id' => $callId, 'result' => 'allow'],
]]);
```

Run the tools again after that. When two decisions reach the API, the first one counts, and the runner goes by what the session's history says.

### Showing the session at the same time

`runWaiting()` does what waits right now and returns, without a pause. Call it in a `follow()` loop, and one process shows the text and answers the tools:

```php
$runner = $events->toolRunner($session->id, [$findOrder]);

foreach ($events->follow($session->id, send: [$message]) as $event) {
    echo $event->type === 'agent.message' ? $event->text() : '';

    $runner->runWaiting($event);

    if ($event->type === 'session.status_idle' && $event->stopReason !== 'requires_action') {
        break;
    }
}
```

Give it every event: it makes no request for one that can't need an answer. Go on past a `requires_action` idle, since one can come even for a call you've just answered. When the API can't be reached, `runWaiting()` throws. Catch that, pause, and call it again until it gets through before you read on. The session sends nothing more while it waits for a result, so no later event would bring you back to it.

### Running each call once

A runner remembers which calls it ran for as long as its process lives. After a crash, the next one would run a call that was already under way again, and two runners on one session would both run it. For a tool that charges a card, keep a `record` that outlives the process:

```php
use Anthropic\Contracts\SessionCallRecordContract;

class CallsInDatabase implements SessionCallRecordContract
{
    public function __construct(private PDO $db) {}

    public function start(string $callId, array $state): bool
    {
        // the unique key decides which of two processes gets the call
        $insert = $this->db->prepare('INSERT INTO session_calls (id, state) VALUES (?, ?) ON CONFLICT DO NOTHING');
        $insert->execute([$callId, json_encode($state)]);

        return $insert->rowCount() === 1;
    }

    public function find(string $callId): ?array
    {
        $select = $this->db->prepare('SELECT state FROM session_calls WHERE id = ?');
        $select->execute([$callId]);
        $state = $select->fetchColumn();

        return $state === false ? null : json_decode($state, true);
    }

    public function put(string $callId, array $state): void
    {
        $this->db->prepare('UPDATE session_calls SET state = ? WHERE id = ?')->execute([json_encode($state), $callId]);
    }
}

$runner = $events->toolRunner($session->id, [$refund], record: new CallsInDatabase($db));
```

A result is stored before it's sent, so a later run sends one that never went out. A call that was started and has no result after `lostAfter` seconds (900 by default) gets an error that says its outcome is unknown, and the agent decides what to do about it. Set that above the time your slowest tool takes, or a second runner gives up on a call the first is still running.

Only `toolRunner()`'s own loop waits for such a lost call. A `follow()` loop hears nothing more from a session that waits, so after a crash call `runUntilDone()` once before you follow again.

### Work that takes longer

The runner runs one call at a time. When a tool starts a long job, return a `ToolRunning`, and give the result later from wherever the job ends:

```php
use Anthropic\Exceptions\ToolError;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;

$export = Tool::make('export_orders', function (string $month, ToolCall $call) use ($queue): ToolRunning {
    $queue->push('export', ['month' => $month, 'session' => $call->sessionId, 'call' => $call->id]);

    return new ToolRunning('Started.');
}, 'Exports a month of orders and gives the link.');

// in the job
$events->finish($sessionId, $callId, $url);

// or when it fails
$events->finish($sessionId, $callId, new ToolError('The export failed. Try a shorter period.'));
```

Run the tools again after `finish()`, as the agent goes on from there. A session's call takes one result, so there's no progress to report and nothing to send at the start. Finish each call, even a failed one, because the agent waits for it. In a session with [async tools](https://platform.claude.com/docs/en/managed-agents/async-tools) it does other work in the meantime, and the same runner answers its calls.

`timeout: 300` ends a run after 5 minutes, never in the middle of a tool. Each look takes at least two requests, so a session at work costs 24 reads a minute or more, out of the 1,200 your organization has.

## Files, repositories and memory stores

`resources` mounts things in the sandbox when the session starts:

```php
$file = $client->files()->upload(['file' => fopen('data.csv', 'r')]);

$session = $client->sessions()->create([
    'agent' => $agent->id,
    'environment_id' => $environment->id,
    'resources' => [
        ['type' => 'file', 'file_id' => $file->id, 'mount_path' => '/data.csv'],
        [
            'type' => 'github_repository',
            'url' => 'https://github.com/example-org/example-repo',
            'authorization_token' => $githubToken,
            'checkout' => ['type' => 'branch', 'name' => 'main'],
        ],
        ['type' => 'memory_store', 'memory_store_id' => 'memstore_01...', 'access' => 'read_only'],
    ],
]);
```

The agent reads that file at `/mnt/session/uploads/data.csv`, and it needs the built-in `read` tool for it: the API refuses to mount a file without one. Later on you can add and remove files, and replace a repository's token. Repositories and memory stores can only be attached at the start.

```php
$resources = $client->sessions()->resources();

$added = $resources->add($session->id, ['type' => 'file', 'file_id' => $file->id]);

foreach ($resources->iterate($session->id) as $resource) {
    $resource->type;      // 'file', 'github_repository' or 'memory_store'
    $resource->mountPath; // '/mnt/session/uploads/data.csv'
}

$resources->update($session->id, 'sesrsc_01...', ['authorization_token' => $newToken]);
$resources->delete($session->id, $added->id);
```

What the agent writes to `/mnt/session/outputs/` comes back through the [Files API](./files.md), a few seconds after the session goes idle:

```php
$files = $client->files()->iterate([
    'scope_id' => $session->id,
    'betas' => ['managed-agents-2026-04-01'],
]);

foreach ($files as $file) {
    // the files you mounted are listed too, and can't be downloaded
    if ($file->downloadable) {
        file_put_contents(basename($file->filename), $client->files()->download($file->id));
    }
}
```

## Changing, listing and deleting sessions

```php
$client->sessions()->update($session->id, ['title' => 'Refund for order #1234']);

$page = $client->sessions()->list([
    'agent_id' => $agent->id,
    'statuses' => ['idle', 'running'],
    'created_at' => ['gte' => new DateTimeImmutable('-7 days')],
]);

$page->nextPage; // the `page` of the next ones
$page->prevPage; // and of the ones before

$client->sessions()->archive($session->id); // keeps the history, takes no more events
$client->sessions()->delete($session->id);  // removes the history, the sandbox and the files it wrote
```

While a session is idle you can also give it other tools, as `['agent' => ['tools' => $tools]]`. That list replaces the session's own, not the agent's. The model, the system prompt and the skills are fixed once it starts.

The API refuses to archive or delete a `running` session, so interrupt it and wait until it's idle:

```php
$client->sessions()->events()->send($session->id, ['events' => [['type' => 'user.interrupt']]]);

while (in_array($client->sessions()->retrieve($session->id)->status, ['running', 'rescheduling'], true)) {
    sleep(1);
}

$client->sessions()->delete($session->id);
```

An interrupt doesn't end the [workflow runs](https://platform.claude.com/docs/en/managed-agents/workflow-runs) an agent with dynamic workflows started, and one can keep the session `running`. While one is open, the API can also refuse to archive or delete an `idle` session. Send a message that asks the agent to stop them first.

## Where it's available

Managed Agents run on the Claude API, [Claude Platform on AWS](../reference/platforms.md#claude-platform-on-aws) and [Google Cloud (Anthropic managed)](../reference/platforms.md#google-cloud-anthropic-managed). Amazon Bedrock has a version of its own on another host, which this client doesn't reach. Create endpoints take 300 requests a minute for your organization, and reads 1,200.

---

For every field, see the [Managed Agents guides](https://platform.claude.com/docs/en/managed-agents/overview) and the [agents](https://platform.claude.com/docs/en/api/beta/agents), [environments](https://platform.claude.com/docs/en/api/beta/environments) and [sessions](https://platform.claude.com/docs/en/api/beta/sessions) references on the Anthropic docs.
