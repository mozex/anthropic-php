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

A custom tool takes only those five keys. The API refuses `strict` and `cache_control`, which the Messages API takes, and a schema with a `$ref`. `permission_policy` says who decides on a call: `always_allow` (the default for custom tools and the built-in set), `always_ask` (you confirm each one, the default for an `mcp_toolset`) or `auto` (Anthropic checks each call: it allows it, denies one it judges high-risk, or asks you when it can't tell). A toolset takes its policy in `default_config`.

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

A session that finishes its work goes `idle`, so you can send it another message days later. Its sandbox is kept for 30 days from its creation; after that a new message starts in an empty one, with the conversation intact.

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

While a session is idle you can also give it other tools, as `['agent' => ['tools' => $tools]]`. That list replaces the session's own, not the agent's. The model, the system prompt and the skills are fixed once it starts. A `running` session has to be interrupted before you archive or delete it.

## Where it's available

Managed Agents run on the Claude API, [Claude Platform on AWS](../reference/platforms.md#claude-platform-on-aws) and [Google Cloud (Anthropic managed)](../reference/platforms.md#google-cloud-anthropic-managed). Amazon Bedrock has a version of its own on another host, which this client doesn't reach. Create endpoints take 300 requests a minute for your organization, and reads 1,200.

---

For every field, see the [Managed Agents guides](https://platform.claude.com/docs/en/managed-agents/overview) and the [agents](https://platform.claude.com/docs/en/api/beta/agents), [environments](https://platform.claude.com/docs/en/api/beta/environments) and [sessions](https://platform.claude.com/docs/en/api/beta/sessions) references on the Anthropic docs.
