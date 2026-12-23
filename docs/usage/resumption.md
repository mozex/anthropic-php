---
title: Resumable Messages
weight: 2
---

Ask Claude for a 30,000-word guide and the reply can stop in the middle of a sentence, because it reached `max_tokens`. With [Resumable Messages](https://platform.claude.com/docs/en/build-with-claude/resumption) (beta), the API gives that reply a token, and your next request carries the same turn on from where it stopped. The same works for a reply that ran into the API's server timeout (60 minutes) or paused with `pause_turn`.

The client can do this for you, or you can send the token back yourself.

## Resuming automatically

Give the factory the most times one turn may be resumed:

```php
$client = Anthropic::factory()
    ->withApiKey('your-api-key')
    ->withMaxRetries(2)
    ->withAutoResume(3)
    ->make();

$stream = $client->messages()->createStreamed([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 32768,
    'messages' => [
        ['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'],
    ],
]);

foreach ($stream->text() as $text) {
    echo $text;
}

$stream->finalMessage()->stop_reason; // 'end_turn'
```

Every Messages call of that client now asks for a token, and a turn that stops with one goes on in another request, up to three here. You get one reply with the content of all of them. `create()` works the same way, though a long answer is better streamed: a single request can outlast your HTTP client's timeout, which applies to each request by itself.

A stream shows each character once. A sentence that was cut goes on in the same block, and the next request is sent while you read, so expect a pause there. If you loop over the raw events, a turn that goes on has `message_delta` events with a null `stop_reason` in the middle: they carry the usage so far, and the one with a `stop_reason` is the end.

The API gives tokens to long replies. One cut at 16,384 tokens can come back without any, so raise `max_tokens` first: 32,768 and more is what this is for.

`max_tokens` is each request's limit too, so the call above can write four times 32,768 tokens. The API bills every request, and the earlier output counts as input on the next one. `usage` adds them all up, with each request listed in `usage.iterations`; `billedTokens()` is their total.

### When a turn comes back unfinished

A turn that reaches your limit comes back as it stands, and so does one the API gives no token. Check `stop_reason` as you would without resuming:

```php
if (in_array($response->stop_reason, ['max_tokens', 'server_timeout'], true)) {
    $response->content;                  // the complete blocks, which can be none
    $response->incomplete_content[0] ?? null; // the block it stopped inside
    $response->resumptionToken();        // null when the API gave none
}
```

With resuming on, a block that was cut isn't in `content`. So a call with a small `max_tokens`, which used to give you the start of an answer, can give an empty `content` and the text in `incomplete_content`, and `finalText()` on its stream is empty too.

### Deciding each time

Pass a check instead of a number, or beside one. It gets the paused turn before each resume, and `false` gives you the reply as it is:

```php
use Anthropic\Resumption\PausedTurn;

->withAutoResume(10, function (PausedTurn $turn): bool {
    // the request that resumes this turn, good for 24 hours
    file_put_contents('guide.json', json_encode($turn->parameters, JSON_PRESERVE_ZERO_FRACTION));

    return $turn->message->usage->billedTokens() < 500_000;
})
```

| Property | What it holds |
|----------|---------------|
| `$turn->message` | The turn so far, a normal response: its blocks, its `stop_reason`, the usage of every request |
| `$turn->parameters` | The resuming request as `create()` takes it, token and betas included |
| `$turn->resumes` | How often the turn was resumed, by the stop reason before it: `['max_tokens' => 2]` |
| `$turn->timesResumed()` | The same as one number |
| `$turn->streamed` | Whether you're reading the turn as a stream |

Saving `parameters` is worth it for expensive turns. A resuming request has the client's own [retries](../reference/configuration.md#retries), and `withMaxRetries()` is 0 unless you set it. If it still fails, the call throws that error and the reply so far is gone, though it's billed. With the parameters saved, you can go on later:

```php
$response = $client->messages()->create(
    (array) json_decode(file_get_contents('guide.json'))
);
```

On a [message thread](./threads.md) the parameters hold the whole conversation and no `thread`, since the API forgets a thread long before a token expires.

That reply holds what came after the pause. Decode the JSON into objects, as above, and not into arrays: an array turns an empty `{}`, such as the `properties` of a tool without arguments, into `[]`, and the API refuses a request that changed. The file holds everything your request did, so keep it where you keep prompts, and remember the tokens of any `mcp_servers`.

### What it leaves alone

- A call with `'resumption' => ['type' => 'disabled']`, which turns it off once.
- Token counts and Message Batches. A batch never gets a token.
- A request where you set `thread` yourself. A [message thread](#on-a-thread) and the [tool runner](./tool-use.md#the-tool-runner) resume their turns.
- A request that redeems a [fallback credit](./messages.md#falling-back-to-another-model), which the API doesn't take together with resuming.

`RefusalFallbackMiddleware` can't be combined with it: `make()` throws. Send the `fallbacks` parameter instead where the API supports it. Only the first request of a turn can fall back, and a fallback model starts its text again after the `fallback` block, so take the earlier text off the screen when that block arrives, but leave it in the history.

If you come from the official SDK: there, this is a middleware (`BetaAutoResumeMiddleware`). Here it's a factory setting because it runs around the retries. A resuming request that fails is retried on its own and never starts the turn over.

## Resuming by hand

Enable it on the request and send the beta:

```php
$request = [
    'model' => 'claude-opus-5-6',
    'max_tokens' => 32768,
    'messages' => [
        ['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'],
    ],
    'betas' => ['resumption-2026-10-08'],
];

$response = $client->messages()->create([...$request, 'resumption' => ['type' => 'enabled']]);

$content = $response->toArray()['content'];

for ($resumed = 0; $resumed < 3 && ($token = $response->resumptionToken()) !== null; $resumed++) {
    $messages = $request['messages'];

    if ($content !== []) {
        $messages[] = ['role' => 'assistant', 'content' => $content];
    }

    $response = $client->messages()->create([
        ...$request,
        'messages' => $messages,
        'resumption' => ['type' => 'enabled', 'token' => $token],
    ]);

    $content = [...$content, ...$response->toArray()['content']];
}
```

The blocks of the whole turn go on one assistant message, as they came. The cut block isn't sent: the token stands for it, and it arrives whole in a later response. Everything else in the request has to stay the same apart from `max_tokens`, `stream`, `service_tier`, `server_timeout_minutes`, `cache_control` and the tokens in `mcp_servers`. If a response had a `container`, send its latest ID too.

Leave a complete `tool_use` block without a result while the turn is paused. When `stop_reason` is `tool_use`, run the calls from every response of the turn, not only the last one's.

A token expires after 24 hours and works only in the organization and workspace that got it. It grows with the cut block, so don't keep it in a short database column.

### On a thread

A [message thread](./threads.md#replies-that-stop-early) does all of this for you: give it `'resumption' => ['type' => 'enabled']` among its fields, and when `isPaused()` is true, `send()` without a message resumes the turn. It keeps the token, the blocks and the fields the turn was given, in its stored state too.

A [tool run](./tool-use.md#the-tool-runner) over a paused thread resumes its turn first, then answers the calls of every part.

### In a stream

The end of a paused stream has the token, and the resuming one sends the cut block again from its start:

```php
// content_block_stop of the block that was cut
$response->incomplete; // true

// message_delta
$response->delta->stop_details->resumption->type;  // 'available'
$response->delta->stop_details->resumption->token; // 'Er0BCkYIBxgC...'

// content_block_delta in the resuming stream
$response->replayed; // true for what the paused stream already sent
```

`finalMessage()` puts a cut block in `incomplete_content`, as a response without streaming has it. If you print deltas yourself, skip those with `replayed` set to `true`.

## The server timeout

`server_timeout_minutes` shortens the 60 minutes the API works on one request, down to 15. It needs the same beta:

```php
'server_timeout_minutes' => 20,
```

On Claude Models on Google Cloud (Anthropic managed), a request can end after 30 minutes without a token, so set 15 to 29 there.

## Stops without a token

`stop_details.resumption` has the type `unavailable` when the turn can't go on. Some requests can pause only right after a server tool: those with a strict tool or an output format, some with `stop_sequences`, and any on a model before Claude Opus 4.8. A short reply might not get a token either, and a compaction request never does.

You can start the turn again, or send a user message after the complete blocks and ask Claude to go on. For that, answer each `tool_use` block first and leave out a `server_tool_use` or `mcp_tool_use` block that has no result. Claude doesn't see the cut block unless you copy its text into a `text` block at the end of the assistant message.

A refusal can have the type `available_on_other_model`. Its token is for a fallback model, for five minutes, so `resumptionToken()` doesn't return it: read `$response->stop_details->resumption->token` and follow [the refusals page](https://platform.claude.com/docs/en/build-with-claude/resumption-refusals).

## Errors

| Code | What to do |
|------|------------|
| `resumption_request_changed` | Something in the request differs from the first one, or `max_tokens` is too low: correct it and send the same token |
| `resumption_token_invalid` | Send the token exactly as it came |
| `resumption_token_unusable` | It expired, or belongs to another workspace: start the turn again |
| `resumption_token_required` | The messages end in a paused turn and the request has no token |
| `resumption_token_check_unavailable` | A 529: send the same request again |

Read the code with [`getErrorCode()`](../reference/error-handling.md#error-codes). The key order in `tools` and `output_config` counts as part of the request, which matters if you store it in a database column that sorts JSON keys.

## Testing

The [fake client](../reference/testing.md) answers with what you queue and resumes nothing by itself, so a test of your handling queues the unfinished reply:

```php
use Anthropic\Testing\Enums\OverrideStrategy;

$client = new ClientFake([
    CreateResponse::fake([
        'content' => [],
        'incomplete_content' => [['type' => 'incomplete_text', 'text' => 'An ind', 'citations' => null]],
        'stop_reason' => 'max_tokens',
        'stop_details' => ['type' => 'max_tokens', 'resumption' => ['type' => 'available', 'token' => 'Er0BCkYIBxgC']],
    ], strategy: OverrideStrategy::Replace),
]);
```

`Replace` takes your empty `content` as it is, where the default merge would keep the fixture's text. On a thread, queue the reply that finishes the turn after it and call `send()` without a message.
