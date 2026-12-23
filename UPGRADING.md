# Upgrading

## To 1.19.0

### The Client Contract Gains agents(), environments() And sessions()

**Likelihood Of Impact: Low**

For implementers of the contracts: `ClientContract` has three new methods, for Claude Managed Agents. A class of your own that implements it needs them:

```php
public function agents(): AgentsContract;
public function environments(): EnvironmentsContract;
public function sessions(): SessionsContract;
```

`Client` and `ClientFake` implement them. No class is final, so a subclass of either that already declares one of these methods needs its signature, or a new name for its method.

If you use `mozex/anthropic-laravel`, update both packages together: `composer update mozex/anthropic-php mozex/anthropic-laravel`. Its versions below 1.19 implement `ClientContract` without the new methods, so Composer keeps this release away from them.

## To 1.18.0

### A Float In The Messages Stays One

**Likelihood Of Impact: Very Low**

A float without a fraction inside `messages`, such as one in a tool input you send back, goes out as `1.0`, where it used to go out as `1`: the block is then the one Claude wrote. Everywhere else a whole float still goes out as an integer. A test that compares a request's raw body may need the new form.

### Replies With Resumable Messages Enabled

**Likelihood Of Impact: Low**

If you already send `resumption` yourself, `finalMessage()`, `currentMessage()` and `MessageAccumulator` now put a block that was cut in `incomplete_content`, as the API does without streaming. It used to stay in `content`, where sending it back was an error. `stop_details` is set on every reply then, so check its `type` or the `stop_reason` before you treat one as a refusal.

A message thread with `resumption` enabled now resumes a paused turn itself: `send()` without a message sends the token, so drop yours. A message after a reply that was cut short goes with the text it was cut in and an answer to each call it left, which you may have been adding.

A request with `resumption` enabled throws on a client with `RefusalFallbackMiddleware`, whose retries need a token the API doesn't give then. Send the `fallbacks` parameter for refusals where the API takes it, or leave `resumption` out.

`parse()` on a reply that stopped with `server_timeout` throws a `StructuredOutputException` whose `reason` is `server_timeout`, where it was `no_json` or `invalid`.

### Answers To Claude's Wait Calls

**Likelihood Of Impact: Very Low**

If your requests already have the `wait_20261101` tool, a message thread and the tool runner now answer its calls with the next request. An answer you give yourself still wins, and so does a tool object of your own for it in the runner. With the plain definition among a run's tools, a `wait` call used to be answered with "Tool 'wait' not found".

### settings() Has One More Value

**Likelihood Of Impact: Very Low**

`$client->settings()->toArray()` has a `max_resumes` key at its end, `null` unless you use `withAutoResume()`.

## To 1.17.0

### Nullable Properties Of A Structured Output Class Are Asked For

**Likelihood Of Impact: Medium**

`Schema::format(Lead::class)` sends a nullable property (`?int $seats`, with no default or a `null` one) as required, with `null` as a value Claude can give, where it used to be optional. Claude can skip an optional property whose value your input has, and `parse()` then gave `null` without an error. Your class needs no change, and `parse()` takes `null` for the property as well as a reply without it. A class with more than 16 of them, those of the classes it holds counted and enums not, goes out as before, since the API takes no more on Claude 5.5 and earlier.

`Schema::of(Lead::class)` now allows `null` for such a property (`'type' => ['integer', 'null']`), so a test that compares it, or the format, needs the new shape. If you send 16 of them beside strict tools whose own schemas have type lists or an `anyOf`, the request can pass the API's limit: give one a default, or split the class.

### Schema::sanitize() Moves Every Keyword That Isn't JSON Schema's

**Likelihood Of Impact: Low**

A keyword such as OpenAPI's `nullable` or an `x-order` goes into the property's description, as `minimum` does, since models later than Claude 5.5 refuse it. A list of types beside an `enum` or a `const` is dropped, which the API refuses on every model. The schema of a tool with `strict: true` changes the same way.

### parse() Throws On Replies That Aren't Finished

**Likelihood Of Impact: Low**

`parse()` throws a `StructuredOutputException` before it reads the reply when `stop_reason` is `schema_enforcement_failed` (new on models later than Claude 5.5: the output never matched the schema), `pause_turn`, or `model_context_window_exceeded`, whose `reason` is `max_tokens`. All three used to be parsed, and mostly ended as `no_json` or `invalid`. Code that matches on `reason` may want an arm for the two new values, `schema_enforcement_failed` and `pause_turn`.

### An Empty Object Inside A Tool Input Stays One

**Likelihood Of Impact: Low**

`toArray()` on a reply gives an empty object inside a `tool_use`, `server_tool_use` or `mcp_tool_use` block's `input` as an `ArrayObject`, which encodes as `{}`, as it already did for an input that is empty itself. It used to be `[]`, and Claude Opus 5.6, Sonnet 5.6 and Fable 5.2 refuse the thinking that follows a call sent back with it. An object whose keys count from 0 keeps them the same way. The empty objects in the schemas of a `Tool`'s own `toArray()`, and of the tools an `mcp_tool_listing` or `tool_changes` block lists, stay objects too. `$block->input` holds plain arrays, as before, so read the input there; code that passes `toArray()['content'][0]['input']['filter']` to a function that wants an array needs `(array)`.

### A Stream Reports When Its Body Runs Out Or Fails

**Likelihood Of Impact: Low**

A Messages stream whose body ends before `message_stop`, or fails to read (a dropped connection), now calls the factory's `withStreamCompletionHandler()` as its loop ends, where it used to wait for the stream to be dropped. The handler still runs once, with `completed()` false, but an exception it throws for a body that ran out now comes out of your loop (and `finalMessage()`), where the destructor used to swallow it.

### A Stream That Goes Silent Throws TimeoutException

**Likelihood Of Impact: Low**

A stream that sends nothing for twice the HTTP client's timeout throws `Anthropic\Exceptions\TimeoutException` out of your loop, as a request that times out does. It used to throw the HTTP client's own `RuntimeException` ("Unable to read from stream"). `TimeoutException` isn't a `RuntimeException`, so a `catch` for that around a stream needs `TransporterException` beside it.

### Streamed Requests Don't Follow Redirects

**Likelihood Of Impact: Low**

A stream and `batches()->results()` no longer follow a redirect with the Guzzle client, which the other calls never did: one would send your key and prompt to another host. A 3xx throws an `ErrorException` with its status. If your gateway redirects, set the base URI to where it leads.

### Fallbacks Follow The Current Fallback Credit Rules

**Likelihood Of Impact: Low**

`RefusalFallbackMiddleware` continues a refused stream unless `fallback_has_prefill_claim` is `false`, where it needed `true`: cloud platforms can leave the field out. Once a server tool or an MCP tool has run, a retry the API rejects is sent again from the start only where the platform redeems the token no other way, so you may get the refusal, or the API's error, where the tool used to run twice. A turn with a `fallback` block also goes back without the refused model's thinking and its unfinished server tool calls. In `usage.iterations`, the attempt that served is always a `fallback_message`, under the model name the API answered with rather than the one in your list, so code that prices attempts by your list's names needs the API's.

### RefusalFallbackMiddleware Doesn't Hop A Thread's Continue

**Likelihood Of Impact: Low**

A request continuing a message thread (`thread: {type: continue}`) holds only the new messages, so `RefusalFallbackMiddleware` sends it to the model the conversation is pinned to and returns its refusal as it is, instead of asking the next model. `messages()->thread()`, new in this release, sends the whole history again on the turn after a refusal, and the fallbacks apply there. If you write the `thread` parameter yourself, send the whole history again.

### iterate() Goes On Past An Empty Page, And Throws When It's Stuck

**Likelihood Of Impact: Low**

A walk used to end at a page without items, or at one whose cursor was missing or the same as the last, even when `has_more` said there was more, and the rest was left out without a word. It now goes on past an empty page while there's a new cursor, and throws a `RuntimeException` when a page says there's more without one, after giving you that page's items. A test that queues a list fake with `'has_more' => true` needs a cursor and a next page: `ListResponse::fake(['has_more' => true, 'last_id' => 'claude-sonnet-4-6'])`, then `ListResponse::fake()`.

### Files Calls Go Out On The GA API

**Likelihood Of Impact: Low**

The Files calls no longer send the `files-api-2025-04-14` beta header, except a list that pages with `after_id` or `before_id`, which only the beta takes. A list answers on the GA shape: `nextPage` holds the next page's `page`, `firstId`, `lastId` and `hasMore` are filled from the page's files and `nextPage`, so code reading them keeps working, and `iterate()` follows `nextPage`. If you send the beta on every request (with `withHttpHeader()` or `betas`), take it out: with it, the Files calls keep the beta's shapes, and `expiresAt` stays `null`.

`FileListResponse::fake()` and `FileResponse::fake()` build the GA payloads, so a fake list's `toArray()` has `next_page` and a fake file's has `expires_at`. A test comparing either with a literal array needs the new key.

### IDs Are Encoded In The Path

**Likelihood Of Impact: Low**

Every method that takes an ID puts it in the path percent-encoded, as the official SDKs do, so an ID from outside your app can't send the request to another endpoint. An empty ID, `.` and `..` throw an `InvalidArgumentException` before anything is sent. The IDs the API gives you go out unchanged, and `models()->retrieve()` keeps the slashes in a gateway's model name. Code that passed a longer path as an ID, such as `files()->retrieveMetadata($id.'/content')`, needs the method for it or `request()`, and an ID you encoded yourself goes out encoded twice, so pass it as it is.

### Booleans In The Query String Go As true Or false

**Likelihood Of Impact: Low**

A boolean query parameter, at any depth, goes out as `true` or `false`, as the official SDKs send it, where earlier releases sent `1` or `0`. The API reads both. A test of your own that asserts the query string, such as `include_archived=1`, needs the new form.

### Nested Lists In The Query String Go As key[]

**Likelihood Of Impact: Low**

A list inside a map, such as the analytics endpoints' `tags` filter, goes out as `tags[claude_project][cost_code][]=CC4410`, the form the API reference gives, where earlier releases sent `tags[claude_project][cost_code][0]=CC4410`. A list of maps inside another array keeps its indexes. Only `request()` could send one before, so a test of your own that asserts such a query string needs the new form.

### Objects In The Query String Are Sent Or Throw

**Likelihood Of Impact: Low**

Earlier releases left an object without public properties out of the query without a word, so a filter given as a `Stringable` disappeared and the list came back whole. At any depth, a `Stringable` goes as its text, a date in RFC 3339 (with its fraction of a second when it has one), an `ArrayObject` or a collection as the list it holds, and any other such object throws an `InvalidArgumentException`. A list named the way the API reference names it, `'roles[]' => ['developer']`, is the same as `'roles' => ['developer']`.

### A POST Without Parameters Sends An Empty Object

**Likelihood Of Impact: Low**

A `POST` or `PUT` with no parameters, such as a batch's `cancel()` or `request('POST', $path)`, now sends the body `{}` where it sent `[]`, which the API refuses on endpoints that read a body ("The request body must be a JSON object, got list").

### Values That Can't Be Sent Throw As They're Set

**Likelihood Of Impact: Low**

A key, an auth token or a header value with a line break or another control character inside throws an `InvalidArgumentException` that names the setting, where the HTTP client used to throw as the request was sent, with the key in its message. `withTimeout()` and `withConnectTimeout()` throw on a negative number. `withApiKey()` and `withAuthToken()` still trim what surrounds the value, such as a file's last line break.

### Errors And Request IDs Of A Cloud Platform's Own Layer Are Read

**Likelihood Of Impact: Low**

An error answered as `{"message": "..."}` or `{"Message": "..."}`, as the gateways of AWS and Azure answer, gives that text as the exception's message, where it used to be the raw JSON. When a response has no `request-id`, `getRequestId()` and `$response->meta()->requestId` give AWS's `x-amzn-requestid` or Azure's `apim-request-id`, where they gave `null`; `custom` keeps both headers as well. `getRetryAfter()` gives 31 days at most.

### fromEnvironment() Reads Profiles And Workload Identity Federation

**Likelihood Of Impact: Low**

With neither `ANTHROPIC_API_KEY` nor `ANTHROPIC_AUTH_TOKEN` set, `Anthropic::fromEnvironment()` threw. It now takes the credentials the official SDKs find instead: the profile `ANTHROPIC_PROFILE` names, the workload identity federation variables, or the active profile on disk (`ANTHROPIC_CONFIG_DIR`, `%APPDATA%\Anthropic` or `~/.config/anthropic`). It still throws when there are none, and, on Linux and macOS, for a profile whose files others on the machine can change or read (an `UnsafeFileException`). A test that counted on the exception should set `ANTHROPIC_CONFIG_DIR` to an empty directory, so a profile on the machine running it can't answer.

### Spans Count Every Attempt's Tokens

**Likelihood Of Impact: Low**

When an answer lists the attempts of a fallback in `usage.iterations`, the `gen_ai.usage.*` attributes of `OpenTelemetryMiddleware` sum them, as the official SDKs' spans do, where they held the last attempt's counts. They're higher for such a call and the same for any other. A body over 8 MB, such as a request full of images, isn't read any more, so its span has no model or settings.

### The Client Contract Gains skills(), userProfiles() And organization()

**Likelihood Of Impact: Low**

For implementers of the contracts: `ClientContract` has three new methods, for custom skills, user profiles and the Admin API. A class of your own that implements it needs them:

```php
public function skills(): SkillsContract;
public function userProfiles(): UserProfilesContract;
public function organization(): OrganizationContract;
```

`Client` and `ClientFake` implement them. No class is final, so a subclass of either that already declares one of these methods needs its signature, or a new name for its method.

### Older Versions Of anthropic-laravel Do Not Install Beside It

**Likelihood Of Impact: Low**

If you use `mozex/anthropic-laravel`, update both packages together: `composer update mozex/anthropic-php mozex/anthropic-laravel`. Its versions 1.13 to 1.16 implement `ClientContract` without the methods above, so Composer keeps this release away from every version below 1.17. An app that can't move to it, such as one on Laravel 11, stays on 1.16 of this package.

### New Methods On Classes You May Extend

**Likelihood Of Impact: Low**

No class is final, so a subclass that already has a method of one of these names needs its signature, or a new name for its method:

```php
// the Messages StreamResponse
public function onEnd(Closure $callback): static;
public function close(): void;

// Resources\Messages and Testing\Resources\MessagesTestResource
public function thread(array $parameters = [], bool $continueUnthreaded = false): MessageThread;
public function toolRunner(array $parameters, array $tools = [], ?int $maxIterations = null, MessageThread|bool $thread = true, bool $stream = false, bool $runToolsEagerly = false): ToolRunner|StreamingToolRunner;

// Resources\Files and Testing\Resources\FilesTestResource
public function downloadStream(string $fileId): StreamInterface;

// Factory
public function withPlatform(Platform $platform): self;
public function withCredentials(Credentials $credentials): self;

// ErrorException
public function getErrorCode(): ?string;

// ToolError
public function resultContent(): string|array;

// StructuredOutputException
public static function windowExceeded(): self;
public static function schemaEnforcementFailed(): self;
public static function paused(): self;

// Anthropic
public static function webhook(?string $secret = null): Webhook;
```

## To 1.16.0

### Messages Responses Gain parse()

**Likelihood Of Impact: Low**

The Messages `CreateResponse` and `StreamResponse` gain `parse()`, which turns a structured output reply into a class or a checked value. A subclass of either that declares `parse()` with another signature no longer loads.

### Description Also Targets Functions And Methods

**Likelihood Of Impact: Low**

`Anthropic\Schema\Attributes\Description` can now describe a tool's closure or `__invoke()`, so it targets functions and methods too. Code that reads the attribute's targets through reflection sees the two new flags.

## To 1.15.0

### RefusalFallbackMiddleware Handles Streams, And Takes Every fallback Block Out Of The History

**Likelihood Of Impact: Low**

A streamed request through `RefusalFallbackMiddleware` used to pass through untouched. A refused stream now goes on with the next model's events spliced onto it, behind a `fallback` block, and the fallback is requested while you read the stream. So its errors come out of your loop, and the callback and the `FallbackState` run during it. The middleware also takes every `fallback` block out of the assistant turns you send back, where it used to take only those at the front of a turn, as the official SDKs' middleware does: a spliced stream puts one in the middle. In a turn that had one, it also drops a `tool_use` no `tool_result` answers, which a stream refused in the middle of a tool call leaves behind.

### A Messages Response's stop_reason Can Be Null

**Likelihood Of Impact: Low**

`CreateResponse::$stop_reason` is `?string` now, as the API's own type is. A response from `create()` always has one. Only a message folded from a stream before its `message_delta` has `null`: `currentMessage()` mid-stream, `finalMessage()` on a stream cut off before it, or `MessageAccumulator::message()`. So code that reads it from `create()` keeps working. Static analysis may flag code that passes it where a `string` is needed: add `?? ''`, or compare it to a string, as before.

The Messages `StreamResponse` gains `text()`, `finalMessage()`, `finalText()`, `currentMessage()`, `onEvent()`, `onText()`, `onThinking()`, `onContentBlock()`, `onMessage()` and `as()`, and its `getIterator()` is typed `Generator<int, TResponse>`. A subclass that declares one of them with another signature no longer loads. A fake stream built from a list of events without a `message_start` now reports no usage or model, as a real stream never lacks one.

## To 1.14.0

### The Transporter Contract Gains streamCompletionHandler()

**Likelihood Of Impact: Low**

For implementers of the `@internal` `TransporterContract`: it has a new `streamCompletionHandler()` method, which returns the factory's `withStreamCompletionHandler()` (or null), and the Messages resource passes it to each stream. A transporter of your own needs it:

```php
public function streamCompletionHandler(): ?Closure;
```

`CreateResponseUsage` gains `billedInputTokens()`, `billedOutputTokens()`, `billedTokens()` and `rateLimitTokens()`, and the Messages `StreamResponse` gains `usage()`, `model()`, `completed()` and `durationMs()`, so a subclass that declares one of them with another signature no longer loads. It also gains `__clone()` and `__destruct()`: a subclass with its own must call the parent's, or a dropped stream never reaches the handler. A test that streams through a `Mockery::mock(TransporterContract::class)` needs `->shouldReceive('streamCompletionHandler')->andReturn(null)`.

## To 1.13.0

### An Empty ClientFake Answers Every Call

**Likelihood Of Impact: Low**

A `ClientFake` given no responses used to throw on its first call. It now answers each call with its method's default fake, such as `CreateResponse::fake()`, until you queue a response. A test that relied on the throw calls `preventStrayRequests()` on the fake. Running out of queued responses still throws, now a `RuntimeException` (an `Exception`, which still catches it) whose message starts with the old `No fake responses left.` and goes on to name the call, so an exact comparison of the message fails. A queued response that doesn't fit the method throws one too, where it used to be a `TypeError`.

`CreateStreamedResponse::fake()` and `BatchResultResponse::fake()` take a list (of events or result lines) or, for a stream, a `CreateResponse` as well as a resource, and their answers now carry the other fakes' rate-limit headers and request ID, so `meta()` on them is no longer empty. Pass headers of your own as the second argument. A subclass that overrides either `fake()` with the old one-argument signature no longer loads: add `?array $headers = null`.

`ClientFake::record()` gains an optional second argument, the type the method returns, and `sent()` and `assertSentTimes()` are public. A subclass of your own that already declares `record()`, `sent()`, `assertSentTimes()`, `assertSentInOrder()`, `respondTo()` or `preventStrayRequests()` with another signature, or overrides `record()` without the new argument, no longer loads; so does a test resource subclass declaring `assertSentTimes()`. The exceptions gain a static `fake()`, with the same effect on a subclass that declares one.

### The Batches Contract Gains wait()

**Likelihood Of Impact: Low**

For implementers of `BatchesContract`: it has a new `wait()` method, which retrieves a batch until it has ended. A class of your own that implements it needs the method, which the `Anthropic\Resources\Concerns\WaitsForBatches` trait provides over your `retrieve()`:

```php
public function wait(string $id, int $interval = 60, ?int $timeout = null, ?Closure $sleep = null): BatchResponse;
```

`ClientFake`'s test resource implements it. No class is final, so a subclass of the Batches resource or its test resource that already declares `wait()` needs this signature, or a new name for its method.

### The Messages Contract Gains fits() And trimToFit()

**Likelihood Of Impact: Low**

For implementers of `MessagesContract`: it has new `fits()` and `trimToFit()` methods, which count a request against a limit and drop the oldest turns until it fits. A class of your own that implements it needs them, which the `Anthropic\Resources\Concerns\CountsToFit` trait provides over your `countTokens()`:

```php
public function fits(array $parameters, int $limit): bool;

public function trimToFit(array $parameters, int $limit): array;
```

`ClientFake`'s test resource implements them. No class is final, so a subclass of the Messages resource or its test resource that already declares either needs these signatures, or a new name for its method.

### The Batch DTOs Gain Helpers

**Likelihood Of Impact: Low**

`BatchResponse` gains `isEnded()`, and `BatchResultResponse` gains `succeeded()`, `errored()`, `canceled()` and `expired()`, so a subclass that declares one of them with another signature no longer loads.

## To 1.12.0

### ErrorException Gains context()

**Likelihood Of Impact: Low**

`ErrorException` has a new public `context()` method, which returns the request ID, the status, the error type, the `retry-after` seconds and the error code for a log entry. Laravel's exception handler, Sentry and Flare call it on their own. A subclass of your own that already defines `context()` without the `array` return type, or with required parameters, no longer loads: rename it, or declare it as `public function context(): array`.

### The Transporter Contract Gains settings()

**Likelihood Of Impact: Low**

For implementers of the `@internal` `TransporterContract`: it has a new `settings()` method, which returns a `ClientSettings` with the base URI, the API version, the betas, the workspace, the retries and the timeouts. `Client::settings()` reads it. A transporter of your own needs it:

```php
public function settings(): ClientSettings;
```

No class is final, so a subclass of `Client` that already declares `settings()` needs this signature, or a new name.

### The Models DTO Gains Lifecycle Helpers

**Likelihood Of Impact: Low**

`RetrieveResponse` gains `isRetired()`, `isRetiring()`, `isRetirementOverdue()` and `retirementDate()`, so a subclass that declares one of them with another signature no longer loads.

### ClientFake Gains Connection Views

**Likelihood Of Impact: Low**

`ClientFake` has new `onConnection()`, `assertSentOn()` and `assertNotSentOn()` methods and a protected `$connection` property, so a framework can hand out one view of a fake per connection, and `TestRequest` has `connection()` and a fifth constructor argument for it. `Factory` has a new `withConfig()`. A subclass of your own that already declares one of them with another signature no longer loads.

### Error Statuses Throw Subclasses Of ErrorException

**Likelihood Of Impact: Low**

Each error status now throws its own subclass of `ErrorException`, such as `NotFoundException` for a 404 or `OverloadedException` for a 529, and an error in the middle of a stream throws the subclass of its error type. Every `catch (ErrorException $e)` and `$e instanceof ErrorException` keeps working. Code that compares the exact class, such as `get_class($e) === ErrorException::class`, no longer matches: use `instanceof`. Error trackers that group by class name file these under the new names. A `rate_limit_error` in the middle of a stream is now a `RateLimitException`, so a `catch (RateLimitException $e)` sees it too, with status 200 and no `Retry-After`.

Connection failures throw `ConnectionException`, and timeouts `TimeoutException` (a `ConnectionException`), both subclasses of `TransporterException`, so `catch (TransporterException $e)` still catches them.

### The Contracts Gain withOptions()

**Likelihood Of Impact: Low**

For implementers of the contracts: `ClientContract` and the `@internal` `TransporterContract` have a new `withOptions(array $options)` method, which returns a client (or transporter) whose requests carry extra headers, query parameters, betas, an API version, a workspace or a user profile. A class of your own that implements either interface needs it:

```php
// ClientContract
public function withOptions(array $options): ClientContract;

// TransporterContract
public function withOptions(array $options): self;
```

`ClientFake` implements it, sharing its queue with the fake it returns.

### The Contracts Gain request() And iterate()

**Likelihood Of Impact: Low**

For implementers of the contracts: `ClientContract` has a new `request()` method, which sends a request to any API path, and `ModelsContract`, `BatchesContract` and `FilesContract` have a new `iterate()`, which walks every page of `list()`. The `@internal` `TransporterContract` has a new `requestRaw()`. A class of your own that implements one of them needs the method:

```php
// ClientContract
public function request(string $method, string $path, array $parameters = []): RawResponse;

// ModelsContract, BatchesContract, FilesContract
public function iterate(array $parameters = []): Generator;

// TransporterContract
public function requestRaw(Payload $payload): Response;
```

`ClientFake` and its test resources implement them. No class is final, so a subclass of `Client`, `ClientFake`, the Models, Batches or Files resources or their test resources that already declares a `request()` or `iterate()` method of its own needs these signatures, or a new name for its method.

### A List In The Query Is Sent As key[]=

**Likelihood Of Impact: Low**

A list in a query parameter, such as the Models list's `lifecycle`, now goes out as `lifecycle[]=retired` once per value. Before, it went out as `lifecycle[0]=retired`, which the API accepts and ignores, so the filter did nothing. If your code passed such a list, the results now follow it.

## To 1.10.0

### Every Error Status Throws ErrorException

**Likelihood Of Impact: Medium**

A streamed request that fails with a 4xx or 5xx status, such as a 529 overload, used to throw `TransporterException`. It now throws `ErrorException` (or `RateLimitException` for a 429) with the API's error type, the same as a request that isn't streamed. A response with a status of 400 or above whose body isn't the API's JSON, such as a proxy's HTML error page or a plain-text 503, used to throw `UnserializableResponse` or a `TypeError`. It now throws `ErrorException` with that status, `getErrorType()` returning `null`, and the first line of the page's text as the message (a 429 is a `RateLimitException` with the type `rate_limit_error`).

If you catch `TransporterException` around a stream to retry overloads, or `UnserializableResponse` to detect a gateway error, catch `ErrorException` there as well:

```php
try {
    foreach ($client->messages()->createStreamed($parameters) as $event) {
        // ...
    }
} catch (ErrorException $e) {
    if ($e->getErrorType() === 'overloaded_error') {
        // retry later
    }
}
```

`files()->download()` throws the same way, where it used to return an error page as the file's contents.

### toArray() Returns Every Field The API Sent

**Likelihood Of Impact: Low**

`toArray()` and array access on every response now return every key the API sent, in the API's order: fields this release doesn't type yet, and fields sent as `null`, such as `diagnostics`, `stop_details` and `container`. A response's `content` can be sent back to the API as it is. A stream event's `toArray()` lists the event's own keys first, so its key order changed.

Array access checks whether the key exists, so `isset($response['diagnostics'])` is now `true` when the API sent `null`. Read such fields through the typed property or with `??`:

```php
$response->diagnostics;             // null
$response['diagnostics'] ?? 'none'; // 'none'
```

A few other arrays gain keys: an errored batch result's `toArray()['error']` has `request_id` beside its type and message, and `meta()->toArray()` has `anthropic-organization-id` (sent on every response), `anthropic-workspace-id`, `retry-after` and the `anthropic-fast-*` headers when the response carries them. Those headers stay in `custom` too, where earlier releases put them.

A `message_delta` event's `delta.stop_details` comes out of `toArray()` with both `category` and `explanation`, as on a response that isn't streamed.

### An Empty Tool Input Is An ArrayObject In toArray()

**Likelihood Of Impact: Low**

The API rejects a replayed tool call whose `input` is `[]`: it wants a JSON object. So an empty `input` on a `tool_use`, `server_tool_use` or `mcp_tool_use` block now comes out of `toArray()` as an `ArrayObject`, which encodes as `{}`. The typed `$block->input` is still `[]`.

Code that reads `toArray()['content'][$i]['input']` may notice: `is_array()` and `empty()` return `false` for it, and array functions such as `array_keys()` throw. `count()`, `foreach` and `??` work as before, and `from()` and `fake()` accept a response's own `toArray()` output. Two `toArray()` calls on the same response no longer compare equal with `===`.

### Nullable Models And List Fields

**Likelihood Of Impact: Low**

The API documents these fields as nullable, and a missing value used to throw a `TypeError`: `maxInputTokens`, `maxTokens` and `capabilities` on a model, and `firstId` and `lastId` on the models and batches lists. They're nullable now, so static analysis may flag code that assumed a value.

`CreateStreamedResponseContentBlockStart::$content` is `array|string|null`: an on-demand compaction block arrives whole with string content. A block start like that threw a `TypeError` before.

### Hand-Written Fake Streams Need Blank Lines Between Events

**Likelihood Of Impact: Low**

Streams are now read per the SSE spec, so `data:` lines that aren't separated by a blank line are joined into one event. A fake stream written by hand needs a blank line after each event, as the helper in the testing docs writes.

### Text Completions Is Deprecated

**Likelihood Of Impact: Low**

The API now rejects `/v1/complete` requests on current models, so `completions()`, `CompletionsContract` and the `Completions` resource are marked `@deprecated`. IDEs and `phpstan/phpstan-deprecation-rules` flag every call to them. They keep working for as long as the API serves your model. Use the Messages API instead.

For implementers of the contracts: a class that implements `ClientContract` inherits the deprecation on its own `completions()` method, so PHPStan flags the calls to it, not the class.

### Base URI Trailing Slash

**Likelihood Of Impact: None (Backwards Compatible)**

A base URI ending in `/`, such as `https://api.anthropic.com/v1/`, used to produce paths like `/v1//messages`. The trailing slash is dropped now.

## To 1.2.0

### ErrorException Is No Longer Final

**Likelihood Of Impact: Low**

`ErrorException` has been changed from `final class` to `class` to allow `RateLimitException` to extend it. Existing `catch (ErrorException $e)` blocks and `instanceof` checks are unaffected. If your code uses `get_class($e) === ErrorException::class` (exact class match), be aware that `RateLimitException` will not match — use `$e instanceof ErrorException` instead.

### ErrorException Now Accepts ResponseInterface

**Likelihood Of Impact: None (Backwards Compatible)**

The `ErrorException` constructor now accepts either a `Psr\Http\Message\ResponseInterface` or an `int` as its second argument. Passing an `int` still works as before but is considered deprecated. The full PSR-7 response is now available via the `$response` property when a `ResponseInterface` is provided:

```php
try {
    $result = $client->messages()->create([...]);
} catch (\Anthropic\Exceptions\ErrorException $e) {
    $e->getStatusCode();                         // works as before
    $e->response?->getHeaderLine('Retry-After'); // new: access full response headers
}
```

### New RateLimitException for HTTP 429 Responses

**Likelihood Of Impact: Low**

HTTP 429 responses now throw `Anthropic\Exceptions\RateLimitException`. This exception **extends** `ErrorException`, so existing `catch (ErrorException $e)` blocks will continue to catch rate limit errors without any changes. The API's original error message is preserved in the exception. If you want to handle rate limits specifically, you can catch it before `ErrorException`:

```php
try {
    $result = $client->messages()->create([...]);
} catch (\Anthropic\Exceptions\RateLimitException $e) {
    // specific rate limit handling
    $retryAfter = $e->response->getHeaderLine('Retry-After');
} catch (\Anthropic\Exceptions\ErrorException $e) {
    // other API errors
}
```

### UnserializableResponse Now Accepts ResponseInterface

**Likelihood Of Impact: None (Backwards Compatible)**

The `UnserializableResponse` exception now accepts an optional `Psr\Http\Message\ResponseInterface` as its second constructor argument. The previous constructor signature still works without changes. When provided, the response is available via the `$response` property for debugging:

```php
try {
    $result = $client->messages()->create([...]);
} catch (\Anthropic\Exceptions\UnserializableResponse $e) {
    $e->response?->getBody(); // inspect the raw response that failed to parse
}
```

### TransporterContract Has a New Method

**Likelihood Of Impact: Low**

The `Anthropic\Contracts\TransporterContract` interface (marked `@internal`) now includes an `addHeader()` method. If you have a custom implementation of this interface, you will need to implement it:

```php
public function addHeader(string $name, string $value): self;
```

### Fakeable Override Strategy

**Likelihood Of Impact: Low**

The `fake()` method on response classes now uses `array_replace_recursive` for merging overrides instead of the previous custom recursive logic. In most cases the behavior is identical. If you need to fully replace an array value rather than merge into it, use the new `OverrideStrategy::Replace` parameter:

```php
use Anthropic\Testing\Enums\OverrideStrategy;

CreateResponse::fake(
    override: ['content' => [['type' => 'text', 'text' => 'Hello']]],
    strategy: OverrideStrategy::Replace,
);
```
