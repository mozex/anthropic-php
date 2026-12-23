---
title: Message Threads
weight: 2
---

A message thread keeps the conversation on the API's side, so each turn sends only its new messages instead of the whole history. It's the `message-threads-2026-08-12` beta, and the thread adds the beta header to every request for you.

```php
$thread = $client->messages()->thread([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'system' => 'Answer in one short sentence.',
]);

$thread->send(['role' => 'user', 'content' => 'My favourite colour is teal.']);
$reply = $thread->send(['role' => 'user', 'content' => 'What is my favourite colour?']);

$reply->content[0]->text; // 'Your favourite colour is teal.'
```

The first `send()` asks the API to keep the conversation (`thread: {type: create}`) under the reply's ID. Every later one continues from the last reply (`thread: {type: continue, previous_message_id: ...}`) and carries only the messages of that turn. `thread()` sends nothing until the first `send()`, and it takes every field `create()` does, with `messages` as the start of the history.

## Turns

`send()` takes a message, a reply, or a list of them, plus fields for that turn alone. Without a message it goes on with a turn that [stopped early](#replies-that-stop-early). `append()` stages messages for the next turn without sending them:

```php
$thread->append(['role' => 'user', 'content' => 'Here is the report.']);
$reply = $thread->send(['role' => 'user', 'content' => 'Summarise it.'], ['max_tokens' => 2048]);
```

`update()` changes the fields of every later turn, and a field set to `null` is removed. `messages()` gives the whole history as a request's `messages` holds it, `lastMessage()` the last reply, `previousMessageId()` the reply the next turn continues from, and `parameters()` the parameters `thread()` takes to rebuild it (the answered messages without their cache breakpoints; pass `continueUnthreaded` again yourself). `parameters()` holds plain arrays, where an empty object inside a tool call is `[]`, so to keep a conversation, [store its state](#storing-a-thread) instead.

A thread runs one turn at a time. Calling `send()` while a turn is in progress throws a `LogicException`.

## What the API keeps

The API keeps the `system` prompt and the `tools` a thread was created with, so a turn that would continue the thread with different ones throws a `LogicException` before anything is sent. To change them, start a new thread from `$thread->parameters()`, or add and remove tools on this one with `tool_addition` and `tool_removal` blocks in a `system` message. A `Tool` object in `tools` goes as its definition.

Some replies are never continued:

| What happened | What the next turn does |
|---------------|-------------------------|
| The API lost the thread (`thread_not_found`), or it was already continued elsewhere (`thread_already_continued`, `thread_continue_in_flight`) | The turn goes again at once as a new thread, with the whole history |
| Claude refused | The refusal isn't recorded, its messages are taken back, and the next turn starts a new thread. Messages staged with `append()` stay, so take a refused one out by going on from `$thread->fork(at: ...)`. A [tool run](./tool-use.md#the-tool-runner) over the thread is taken back whole |
| The output never matched the schema (`schema_enforcement_failed`) | The same as a refusal, but the request was fine: send the message again. Staged messages stay, so a turn sent with `append()` goes again with `send()` alone. A stream that had already sent part of a strict tool call ends with an `error` event instead: its message stays in the history, so call `send()` without one |
| A fallback model wrote the reply (a `fallback_message` in `usage.iterations`) | Starts a new thread, since a thread keeps one model. When the refusal came partway through a stream, the history goes without the refused model's thinking and the tool calls nothing answered. After a server-side fallback the `fallback` block goes back with it, and the API takes one only with a `server-side-fallback` beta, so set `betas` when you build the thread, not on a single turn. The [middleware](./messages.md#falling-back-on-the-client) takes its own blocks out and needs no beta |
| The reply was cut short on a tool call, by `max_tokens`, a full context window or a stop sequence | Starts a new thread, without that call unless your message holds its result. With [Resumable Messages](#replies-that-stop-early) on, the call is whole, so the thread keeps it and answers it |
| A request the API can't thread (`thread_unsupported_request`) | Throws, unless the thread was built with `continueUnthreaded: true` |

The API also holds a thread to the `model`, `thinking`, `tool_choice`, `output_config`, `context_management`, MCP servers and betas of its first request. A turn that changes one gets a `BadRequestException` with the error code `thread_fingerprint_mismatch`, so give an output format when you build the thread, and start a new one to change it.

With `continueUnthreaded: true`, a thread the API loses twice in a row with the same request also goes on without one. `stopThreading()` does the same on purpose: every later turn sends the whole history, with no `thread` and no beta. A history sent again leaves out the cache breakpoints of its earlier messages, which add up over a long conversation past what the API allows, and keeps those of the new ones.

The reply's `container` goes on later turns unless you set one, since container-bound server tools reject a request that leaves it out.

The refusal fallback middleware sends a `continue` to the model the conversation is pinned to and returns its refusal as it is, since another model can't answer it without the history: after a refusal, send the message again, and that turn goes as a new thread with the whole history, which the fallbacks can take.

## Streaming a turn

`sendStream()` sends the next turn and returns its stream:

```php
$stream = $thread->sendStream(['role' => 'user', 'content' => 'Tell me a story.']);

foreach ($stream->text() as $text) {
    echo $text;
}
```

The turn is in progress until the stream is read to its end, fails, or is dropped, so a stream you hold unread keeps the thread busy. Messages appended in the meantime go with the next turn, and a stream dropped before its reply starts takes its turn's messages back. After an exception from one of its callbacks, read the stream on or `close()` it: the exception you caught can keep a stream you no longer hold. A stream that ends early records the blocks that finished (and any unfinished text), and the next turn sends them again in a new thread, since the API keeps a whole reply or none of it. A tool call among them, a web search cut off before its results included, stays in `messages()` but isn't sent unless your next message answers it: the API refuses a history with a call that has no result. A `system` message that got no answer goes after your next user message, since the API refuses a user message right after one. With structured output or a strict tool, a stream that ends early records none of its reply, since what arrived may not match the schema: `send()` without a message tries the turn again.

## Replies that stop early

With [Resumable Messages](./resumption.md) (beta), a reply that ran into `max_tokens`, the server timeout or a `pause_turn` can carry on where it stopped. On a client built with [`withAutoResume()`](./resumption.md#resuming-automatically) the thread does this for you: `send()` returns one whole reply and `sendStream()` one stream, within the same limits as any other call.

Without it, enable `resumption` on the thread. `isPaused()` then says whether a turn can go on, and `send()` without a message goes on with it:

```php
$thread = $client->messages()->thread([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 32768,
    'resumption' => ['type' => 'enabled'],
]);

$thread->send(['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.']);

for ($resumed = 0; $resumed < 3 && $thread->isPaused(); $resumed++) {
    $reply = $thread->send();
}
```

The thread sends the beta header, the token and whatever fields the turn was given (`send($message, ['max_tokens' => 40000])`), since the API refuses a resuming request that changed. If it has lost the thread by then, the whole history goes with the same token. That's common, because the API keeps a thread for an hour at most and a token lasts 24. Each `send()` adds a reply of its own to `messages()`, with the blocks that came after the pause.

A new message ends the paused turn where it is:

- Claude sees the text it was cut in, as the last text block of its turn.
- A tool call nothing answered gets an error result saying it wasn't run, ahead of your message. Put a `tool_result` in the message to answer it yourself.
- A web search or another server tool still running is left out.

A reply can also stop at `max_tokens` or the server timeout with no token, most often a short one. The thread isn't paused then: a message goes on from what Claude wrote, as above, and `send()` without one starts the turn again. A `pause_turn` with no token is still a pause, and `send()` goes on with it as the API wants, with resumption off for that turn. When Claude refuses to go on with a paused turn, the whole turn is taken back with the message that began it. When a resuming request fails instead, nothing is lost: call `send()` again.

An automatic resume that fails is different. `send()` throws, the thread is as it was before the call, and what the turn had written so far is gone, though it's billed. Turn [retries](../reference/configuration.md#retries) on, or keep `PausedTurn::$parameters` in the [check](./resumption.md#deciding-each-time): on a thread they hold the whole conversation, so `create()` can send them after the thread is gone.

A thread keeps the betas it was created with. So the first turn after you turn resuming on for an existing thread starts a new one, with the whole history.

## Tools that keep running

A tool that takes minutes can answer that it's still running, and `finish()` gives its outcome to the thread later. The thread sends it with the next turn and answers Claude's calls of the wait tool. See [Async Tools](./async-tools.md).

## Storing a thread

`toArray()` gives the thread's whole state: its fields, every message in order (a reply with the rest of its response), and how its next turn goes out. JSON-encode it to keep the conversation in a database or a file, and `restore()` takes the JSON back on a new thread, so the conversation goes on in a later request or job:

```php
file_put_contents($path, json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION));

$thread = $client->messages()->thread()->restore(file_get_contents($path));
$thread->send(['role' => 'user', 'content' => 'And again']);
```

The JSON keeps every empty object as `{}`, those inside a tool call's input too, and each reply's blocks as they came: thinking with its signature, server tool blocks, compaction. The flag keeps a `1.0` in a tool call from turning into `1`, a change that can cost you the resuming of a paused turn. Its token is in there too, close to 100 KB for a reply cut at 32,768 tokens, so give the column room. So the restored thread sends what the first one would have, and reads the prompt cache the same way. A threaded conversation continues the API's thread from its last reply. One that stopped threading (`stopThreading()`) sends the whole history each turn, which keeps a conversation on platforms without the beta; add a top-level `cache_control` to its fields and each turn caches the history for the next.

`restore()` also takes the state as arrays, such as JSON decoded into them. `{}` then comes back where the API needs it: a tool call's empty input and a tool definition's schema. An empty object further inside an input stays `[]`, and a model with preserved thinking (Opus 5.6, Sonnet 5.6) then refuses the thinking that came after it, so keep the JSON text. A few things stay out of the state. A tool (a `Tool`, a toolset, the memory tool) goes in as its definition, without its handler, so give the tool runner its tools again. An MCP server's `authorization_token` is left out of `mcp_servers`, so set them again with `update()` after `restore()`. A reply's response headers aren't kept, so a restored reply's `meta()` is empty. And `continueUnthreaded` belongs to the thread you restore onto: `thread(continueUnthreaded: true)->restore($json)`.

## Forks

`fork()` gives an independent thread with the same history and fields. It sends nothing, and its first turn starts a new thread of its own (or none, for a thread that stopped threading), so both can go on separately:

```php
$alternative = $thread->fork();
$alternative->send(['role' => 'user', 'content' => 'Answer that again, at length.']);
```

`fork(at: 2)` keeps only the history's first two messages, as `messages()` lists them, to branch from an earlier point. Cut between a tool call and its results, the branch's next message has to be the `tool_result` blocks answering that call: the API refuses a history that leaves one open.

## Testing

A thread built on the fake sends each turn as a recorded `create()` or `createStreamed()`, so the queue scripts its replies and the assertions see the `thread` and `betas` each turn sent:

```php
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\ClientFake;

$client = new ClientFake([CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']), CreateResponse::fake()]);

$thread = $client->messages()->thread(['model' => 'claude-sonnet-5-6', 'max_tokens' => 1024]);
$thread->send(['role' => 'user', 'content' => 'Hello']);
$thread->send(['role' => 'user', 'content' => 'And again']);

$client->assertSent(Messages::class, fn (string $method, array $parameters): bool => ($parameters['thread']['type'] ?? null) === 'continue');
```


---

For the request field itself, see the [Messages reference](https://platform.claude.com/docs/en/api/beta/messages/create) (`thread`).
