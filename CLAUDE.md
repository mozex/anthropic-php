# anthropic-php

## Project

Community-maintained PHP API client for the Anthropic API (Claude AI). Namespace: `Anthropic\`. Requires PHP 8.2+. Modeled on [openai-php/client](https://github.com/openai-php/client), so when in doubt about patterns or conventions, that repo is a useful reference.

## Commands

```bash
composer install              # Install dependencies
composer lint                 # Fix code style (Pint)
composer test                 # Run ALL checks (lint, types, type-coverage, unit)
composer test:unit            # Run unit tests only (Pest)
composer test:types           # Run PHPStan (level max)
composer test:type-coverage   # Verify 100% type coverage
composer test:lint            # Check code style without fixing
```

Run a single test file:
```bash
./vendor/bin/pest tests/Resources/MessagesTest.php
```

Run a single test by name:
```bash
./vendor/bin/pest --filter="test name substring"
```

## Workflow: Implementing New Features

When asked to develop a new feature, work on a roadmap item, or add support for a new API capability, **always research first, implement second**:

1. **Read the official Anthropic API documentation.** Fetch the relevant pages from `platform.claude.com/docs/` using WebFetch. Understand the exact request schema, response schema, streaming event format, and edge cases. Don't guess or rely on training data alone; the docs may have changed.
2. **Examine existing code patterns.** Read the relevant resource, response DTOs, and tests to understand how similar features are already implemented. Match those patterns exactly.
3. **Build test fixtures from documentation examples.** Never fabricate fixture values. Extract the exact JSON request/response examples from the docs and use those values verbatim (strings, IDs, signatures, text). This way, tests passing means the code actually handles real API responses correctly. For values the docs truncate with "...", drop the trailing dots but keep the rest as-is. If the docs only show a partial response (e.g., just the `content` array), compose the outer envelope from existing fixture patterns.
4. **Implement and test.** Write the code, then run `test:unit`, `test:types`, and `test:lint`.
5. **Update the README** with usage examples that match the documented API, and update this CLAUDE.md if the new feature introduces patterns worth preserving.
6. **Mirror the change in the Laravel wrapper docs.** See the "Keeping the Laravel wrapper docs in sync" section below. Any feature touching user-facing response shapes, request parameters, or control-flow stop reasons must be reviewed against the Laravel package docs.

## Keeping the Laravel wrapper docs in sync

The Laravel wrapper package (`mozex/anthropic-laravel`) carries its own documentation that intentionally does NOT duplicate this package's docs page-for-page. Instead the wrapper docs act as a **shortened, Laravel-flavored layer** with a footer link back to the equivalent page on `mozex.dev/docs/anthropic-php/v1/...` for full detail.

After every documentation change in this package, open the matching Laravel wrapper page and decide whether to mirror, adapt, or defer. Do not skip this step.

### Page mapping

| PHP doc | Laravel doc |
|---------|-------------|
| `docs/usage/messages.md` | `docs/usage/messages.md` |
| `docs/usage/tool-use.md` | `docs/usage/tool-use.md` |
| `docs/usage/structured-output.md` | `docs/usage/structured-output.md` |
| `docs/usage/server-tools.md` | `docs/usage/server-tools.md` |
| `docs/usage/models.md` | `docs/usage/models.md` |
| `docs/usage/streaming.md` | `docs/usage/streaming.md` |
| `docs/usage/thinking.md` | `docs/usage/thinking.md` |
| `docs/usage/citations.md` | `docs/usage/citations.md` |
| `docs/usage/batches.md` | `docs/usage/batches.md` |
| `docs/usage/files.md` | `docs/usage/files.md` |
| `docs/usage/token-counting.md` | `docs/usage/token-counting.md` |
| `docs/usage/completions.md` | `docs/usage/completions.md` |
| `docs/usage/raw-requests.md` | `docs/usage/raw-requests.md` |
| `docs/reference/meta-information.md` | `docs/reference/meta-information.md` |
| `docs/reference/error-handling.md` | `docs/reference/error-handling.md` |
| `docs/reference/testing.md` | `docs/reference/testing.md` |
| `docs/reference/configuration.md` | `docs/reference/configuration.md` |
| (none: the wrapper's own) | `docs/reference/laravel-ai.md` |
| (none: the wrapper's own) | `docs/usage/usage-ledger.md` |
| (none: the wrapper's own) | `docs/usage/token-budgets.md` |
| `docs/reference/configuration.md` ("Reading the settings back") | `docs/reference/diagnostics.md` |

### What belongs in the Laravel docs vs what to defer

**Add (or update) on the Laravel side when:**
- The feature has a natural Laravel idiom — `Log`, `Cache`, `Queue`/`ShouldQueue`, `Storage`, Eloquent, `auth()`, `config()`, controllers, form requests, middleware.
- An existing Laravel example would be subtly wrong without the new field. The `tool_use` dispatcher keyed on the (`toolset_name`, `name`) pair is the canonical example: dispatch on `name` alone and a custom tool sharing a computer or browser member's name runs in its place. (A `tool_use` whose `caller` names code execution is a paused programmatic call: the dispatcher runs it too, and answers it in a message of `tool_result` blocks only.)
- The feature changes control flow users must handle — new `stop_reason` values, refusal responses, pause-and-resume, rate-limit headers they should throttle on. These usually deserve a code snippet, not just a pointer.
- The feature is something a Laravel dev will reach for in normal app flow (persisting `container_upload` file IDs on an Eloquent model, caching the model list, etc.).

**Defer to the PHP docs (just ensure the footer link exists) when:**
- The change is a pure schema detail — optional fields, every nullable, TS SDK union members, full enum lists.
- The PHP example translates 1:1 with no Laravel twist. Repeating it adds maintenance burden without adding value.
- It's reference material — full header lists, complete `toArray()` shapes, every block type variant, tool version history.
- It's a rare edge case. The Laravel page aims for the 80% path; edge cases belong in the PHP docs.

### Style conventions for the Laravel docs

- **Short.** A Laravel page typically runs half the length of its PHP counterpart.
- **Facade-first.** Every example starts with `use Anthropic\Laravel\Facades\Anthropic;` and calls `Anthropic::messages()->create([...])` rather than `$client->messages()->create(...)`.
- **Laravel primitives in examples.** Reach for `Log::warning`, `Cache::remember`, `Storage::disk`, `ShouldQueue` jobs, Eloquent relationships, `auth()->id()`, `now()->addHour()`. A plain PHP code sample is a signal the content probably belongs in the PHP docs, not here.
- **Footer pointer, every page.** Each page ends with a line like: `For ... see the [X page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/...) or the [Anthropic reference](https://platform.claude.com/docs/en/...)`.
- **Plain, human prose.** No em dashes, no AI-flavored filler ("delve into", "leverage", "it's important to note"), mixed sentence rhythm, contractions on.
- **Match the existing voice.** Read a neighboring section before writing a new one so the tone and code-comment style are consistent.

### When in doubt

If the PHP doc change added 150+ lines, the Laravel mirror is usually 20-40 lines plus one or two Laravel-idiomatic examples. If you find yourself copying an entire section verbatim, stop and defer to the PHP docs instead.

## Architecture

Layered design with strict dependency boundaries enforced by architecture tests (`tests/ArchTest.php`):

- **`Contracts/`** -- Interfaces for all major components (Client, Transporter, Resources, Responses)
- **`Resources/`** -- API endpoint implementations (Messages, Completions, Models, Batches, Files). Use `Transportable` and `Streamable` traits. May only depend on Contracts, ValueObjects, Exceptions, and Responses
- **`Responses/`** -- Immutable readonly DTOs with static `from()` factory methods and `toArray()`. Implement `ResponseContract`. May not depend on Resources or Transporters
- **`ValueObjects/`** -- Immutable configuration objects (ApiKey, BaseUri, Headers, Payload, etc.)
- **`Transporters/`** -- HTTP layer (`HttpTransporter`) using PSR-18 client discovery
- **`Enums/`** -- Must be enums only
- **`Exceptions/`** -- Must implement `Throwable`
- **`Tools/`** -- `Tool` (`fromClass()`, `make()`, `toArray()`, `call()`, `result()`, `handles()`). May only use the Schema namespace, `CreateResponseContent`, `ToolError` and `InvalidArgumentException`
- **`Schema/`** -- Structured output: `Schema` (public: `format()`, `of()`, `sanitize()`, `errors()`, `hydrate()`), `ClassSchema` and `Validator` (both `@internal`), and the `Description`, `ListOf` and `Constraints` attributes. May only use `Anthropic\Exceptions\InvalidArgumentException`
- **`Middleware/`** -- Middleware for `Factory::withMiddleware()` (`RefusalFallbackMiddleware`, `FallbackState`, `OpenTelemetryMiddleware`). May only use the exceptions it names, PSR-7, `Psr17Factory` and `open-telemetry/api` (a suggested package, installed in dev with `open-telemetry/sdk` for the in-memory exporter the tests read)
- **`Testing/`** -- `ClientFake` and fake responses for consumer testing. Excluded from PHPStan analysis

**Entry points:** `Anthropic::client($apiKey)` for quick setup, `Anthropic::factory()` for configurable builder.

**Version and base URI:** `withApiVersion()` sets `anthropic-version` (default `2023-06-01`; a blank value keeps it, and a `withHttpHeader('anthropic-version', ...)` still wins, as custom headers are applied last). `withBaseUri()` takes the full API root, `/v1` included, and `BaseUri` only drops a trailing slash: it never adds a path, so a proxy serving the API at its root keeps working. `ANTHROPIC_BASE_URL` means something else: the official SDKs read it as the URL without `/v1` and always append `/v1/...`, path or not (`https://openrouter.ai/api` becomes `.../api/v1/messages`), so code that reads it calls `withBaseUrl()`, which appends `/v1` unless the URL already ends in it.

**Per-request options:** `Client::withOptions()` builds a new transporter through `TransporterContract::withOptions()`, never mutating the shared one; `RequestOptions` (`@internal`) validates the seven keys (unknown ones throw) and merges betas into any `anthropic-beta` header already set. `ClientFake::withOptions()` returns a clone whose `root` holds the queue and the recorded requests for every view; each request records its options for `assertSentWithOptions()`. `Factory::withBaseUrl()` is the one place the official SDKs' `ANTHROPIC_BASE_URL` meaning lives (`fromEnvironment()` and the wrapper use it); `withTimeout()`/`withConnectTimeout()` build a Guzzle client and throw beside `withHttpClient()`.

**Retries and middleware:** `HttpTransporter::send()` runs the middleware pipeline (the first added outermost) around `sendOnce()`, which returns a response for every status (Guzzle's streamed `BadResponseException` unwrapped) and throws only when none came back; the loop retries a `ConnectionException`, a `RetryableException` and a response `shouldRetry()` accepts (a status of 400 or more only: `x-should-retry`, else 408, 409, 429, 5xx) while attempts are left and the body rewinds, closing the retried response's body first, then callers run `throwIfError()`. Delays: `retry-after-ms`, then `ErrorException::retryAfterSeconds()`, when positive (zero or a past date backs off, as in the official SDKs, which set no upper cap), else `min(0.5 * 2^n, 8)` less up to 25%. The sleep is injectable (`withRetrySleep()`), so no test sleeps. `withMiddleware()` takes any callable and stores it as a `Closure`. The logger gets no body, header or query string.

**Raw requests, pagination and polling:** `Client::request()` goes through the `Raw` resource (no contract; the fake records under `Raw::class`), `Payload::raw()` (GET and DELETE parameters in the query, POST and PUT in a JSON body; `ResourceUri::raw()` drops a leading `/` and `v1/`) and `TransporterContract::requestRaw()`, which decodes only an `application/json` or `+json` body that is an object or array and keeps any other as text. `RawTestResource` builds the payload first, so the fake rejects a method the client would. A top-level query list (int keys, gaps included) goes out as `key[]=` (`Payload::buildQuery()`; the API ignores `key[0]=`); a list nested in a map keeps `http_build_query()`'s indexes. `iterate()` on each paging list method is the `Resources\Concerns\Paginates` trait, which the test resources use too, over their own `list()`: a page's `next_page` becomes `page`, else while `has_more` its `last_id` becomes `after_id` (or `first_id` becomes `before_id` when the first call had one), read from `toArray()`, so a list DTO needs no cursor property for it; a cursor equal to the one just sent ends the walk. `batches()->wait()` is the `Resources\Concerns\WaitsForBatches` trait over `retrieve()` (the test resource passes it a sleep that returns at once); its timeout counts the seconds slept, never the clock, so a test needs no time to pass. The results filters (`succeeded()` and the others) read the one-pass stream like `foreach`.

**Refusal fallback:** `Middleware\RefusalFallbackMiddleware` (an invokable for `withMiddleware()`) handles a POST to a path ending in `/messages` only, streamed or not; other paths and a body with `fallback` pass through untouched, and one with `fallbacks` throws. It decodes the body with nested objects kept as `stdClass` (so `{}` replays as `{}`), strips every `fallback` block from assistant turns (its own boundary markers, as the official SDKs' middleware strips them; the API's own, from a server-side fallback, must stay where they are, but its `fallback` parameter stands this middleware down), with a turn that had one losing any `tool_use` no `tool_result` in the request answers (a stream refused mid-call leaves one) and a turn left empty going, merges an entry's allowlisted keys (`model`, `max_tokens`, `thinking`, `output_config` patched per field, `speed`; `null` removes), skips every model that refused this request, sends the credit token as `{token, mode: best_effort}` with the `fallback-credit-2026-07-01` beta, and in `hop()` (shared by both paths) on a 400 for the token retries once when redemption is "temporarily unavailable", then without the claim it just made (streams only), then without the token, drops `speed` on a 429 or 529 when the entry has none, and stitches `fallback` blocks (`to` the model the answer names) and `usage.iterations` (refused attempts in front of the answer's own, or a `fallback_message` entry) into the served body. `FallbackState::$index` (null for the requested model) moves only once a fallback answers 200, so a hop the transporter retries starts over; the wrapper's provider never shares one. The constructor takes `(fallbacks, onFallback, state)`, the official SDK's order. A streamed request's body becomes a `Middleware\RefusalFallbackStream` (`@internal`, a pull `StreamInterface`: `read()` returns as soon as one event is spliced, never waiting to fill the length), which reads the answer event by event, passing each through as it came unless it changes (a reindexed block, a rewritten terminal: decoded with objects kept, so `{}` survives), drops pings, holds `message_start` until the first output (a refusal before any output retries free, the wire opening with the serving start under the first message ID), and on a refusal with a token (or before output) closes the open blocks, swallows its `message_stop`, claims the partial after the last `fallback` block when `fallback_has_prefill_claim` (folded on its own, client `tool_use` left out as the fallback credit guide says, tool inputs decoded as objects, the last text right-trimmed: never through `MessageAccumulator`, whose array decode would break the claim's match), and asks the next entries through the middleware's `hop()` until one streams (a 4xx, 5xx, `ConnectionException` or `RetryableException`, or a fallback that ends or sends an `error` event before any output, moves on with the same token, its `fallback` block dropped; any other exception reaches the reader; an `error` the reader gets comes after the held start). The stream never marks whether a fallback continued the claim or started over, as the official SDKs don't. Each switch queues a `fallback` block (with `trigger`, and `to` the model the fallback's start names), sent only on a fallback's first output, so a chain of refusals before any output sends one per switch; the fallback's terminal carries `usage.iterations` = the refused attempts (each stamped with the chain's model name) then its own (last `fallback_message`, stamped with the model its start names, so `finalMessage()->model` is the resolved one) and its start's `input_transformations` when that start wasn't sent; with no fallback left the refusal goes out with the attempts, its own suppressed start's `input_transformations` and, after a 429, `recommended_model`. The transporter reads a non-seekable body with `getContents()`, never a string cast, so an error the splice throws isn't swallowed. Its tests use the official SDK's `fixtures/refusal-fallback/*.sse` (MIT), in `tests/Helpers/Streams/RefusalFallback*.txt`.

**OpenTelemetry:** `Middleware\OpenTelemetryMiddleware` runs per attempt, so each retry is its own client span, named `anthropic.messages.create` or `anthropic.messages.count_tokens` by path, else the HTTP method; it sets the official SDK's attribute names (`gen_ai.*`, `anthropic.*`, from `src/Lib/Tracing/TraceAttributes.php` in its v1.3.0), never content and no exception event (its message can carry the URL's query), activates the span while the request is sent (so nested instrumentation parents to it) and injects the trace context through the propagator it's given, or the one registered at each request (resolved per call, like the tracer, so a client built before the SDK still records), reads a body only when seekable, JSON by media type and needed (the request's for a Messages call, the response's for one or for an error) and rewinds it, sums the cached tokens into `gen_ai.usage.input_tokens` as the SDKs do, and ends a stream's span at its headers. Every telemetry call is wrapped, so a failure to record never fails the request. The arch suite allows `OpenTelemetry` in this class only.

**Settings and lifecycle helpers:** `Client::settings()` returns `ClientSettings` from `TransporterContract::settings()`: the base URI (its user info removed), the `anthropic-version` and `anthropic-beta` headers as sent, the workspace, the retries and the timeouts `HttpTransporter` was handed (the factory passes only its own Guzzle client's, so yours read `null`); never a credential. It isn't on `ClientContract`, so the fake has none. The Models `RetrieveResponse` has `retirementDate()` (only an RFC 3339 string, else `null`), `isRetired()` and `isRetiring()` straight from `lifecycle` (the reference: "`lifecycle` is the retirement signal"; a past date on a deprecated model means overdue, not retired), and `isRetirementOverdue()`, which takes an optional now.

**Config arrays and connection views:** `Factory::withConfig(array)` applies a framework config's keys (the `CONFIG_KEYS` list; an unknown one throws) with the wrapper's rules: every value is checked before any is applied (a wrong type, `base_url` beside `base_uri`, or a timeout beside `http_client` throws), one credential (a non-blank key wins and clears an earlier token, and the other way round), null, false (`getenv()` of an unset variable) and blank values and a timeout of 0 keep defaults, betas (a list or a comma-separated string) trimmed, de-duplicated and joined into `anthropic-beta`, blank headers skipped, headers last; the Laravel package's `ClientBuilder` builds every connection through it. A credential never sits in a trace's arguments, which Flare collects (it turns `zend.exception_ignore_args` off): `withConfig()`'s `$config`, `withApiKey()`, `withAuthToken()`, `Anthropic::client()`, both `withOptions()` and `RequestOptions::from()`, and every private helper that throws holding a raw config or option value (`configString()`, `configHeaders()`, `arrayOption()`, `stringMap()`), are `#[SensitiveParameter]` (`tests/SensitiveParametersTest.php`); a new one gets the mark and a row there. `ClientFake::onConnection($name)` returns a view sharing the root's queue and records whose requests carry the name (`TestRequest::connection()`), and `assertSentOn()` (with a count form) and `assertNotSentOn()` assert on it; the wrapper's manager hands these views out, and its `AnthropicFake` names the root's own calls `default` through the protected `$connection`.

**Completions is deprecated:** the resource, `CompletionsContract` and both clients' `completions()` carry `@deprecated`, and PHPStan's deprecation rules fail any caller in `src` outside `src/Testing` that isn't deprecated itself. It gets no new features.

**Request flow:** Parameters pass through as-is to the API. `Payload::create()` wraps them, `HttpTransporter` JSON-encodes and sends them. No parameter validation or transformation happens in this client. This means new API parameters (like `thinking.type`, `output_config.effort`) work automatically without code changes on the request side. New features usually only need response DTO updates, tests, and documentation. The one exception is `messages()->fits()` and `trimToFit()` (the `Resources\Concerns\CountsToFit` trait over `countTokens()`), which send `count_tokens` only its own keys from `create()`'s parameters: the reference's nine, the official SDK's beta four (`compaction`, `context_management`, `mcp_servers`, `output_format`, at v1.3.0) and `betas`, which `Payload` turns into the header. `trimToFit()` cuts only before a user turn without a `tool_result`, binary-searching the cuts, and leaves thinking blocks alone: the docs point a thinking conversation to `block_binding.prefix_mismatch_behavior: 'drop_block'`.

**Errors:** `HttpTransporter::throwIfError()` throws for every status of 400 and above, whatever the body: the API's `error` object when there is one (with the body's top-level `request_id` copied into it), otherwise the status and the first line of the body's text (`RateLimitException` for any 429). `ErrorException::forStatus()` picks the subclass by status (400 `BadRequestException` ... 529 `OverloadedException`, other 5xx `InternalServerException`, other 4xx a plain `ErrorException`); a mid-stream `error` event goes through `ErrorException::forType()`, by its error type, since its status is 200. Every subclass extends `ErrorException`, so existing catches keep working. `context()` returns the request ID, status, type, `retry-after` and `error_code` (only those known) for the log context Laravel's handler and the Laravel packages of Sentry and Flare read by duck typing; `getErrorType()` returns only a string, so `context()` can never throw inside reporting. Never add a `report()`, which would stop Laravel's own reporting. Guzzle's streamed requests throw on 4xx and 5xx, so `sendRequest()` unwraps any `BadResponseException` into the same check; any other client exception is a `TimeoutException` when its message says it timed out, a `ConnectionException` for a PSR-18 `NetworkExceptionInterface` or a Guzzle `RequestException` without a response, else a `TransporterException`.

**Usage helpers:** `CreateResponseUsage::billedInputTokens()` (input, cache writes, cache reads), `billedOutputTokens()`, `billedTokens()` and `rateLimitTokens()` (input, cache writes, output) sum across `iterations` when it's a non-empty list, else the top-level counts, since the top level leaves out a compaction step and the advisor's calls, and a server-side fallback lists each attempt there. A stream's folded `usage()` goes through `CreateResponseUsage::from()` for them; the streamed usage DTO is one event's partial counts, so it has none.

**Structured output:** a class becomes a schema only through an explicit `Schema::format(Person::class)` in `output_config.format`, never by the resources expanding a class name: parameters still pass through as they are, so the fake, batches, `request()` and the wrapper get it for free. `ClassSchema` reads the constructor's parameters (attributes declared for both properties and parameters, since a promoted parameter's attribute applies to both): a nullable parameter is optional, as the official PHP SDK's inference makes it, and so is a defaulted one, as Pydantic makes it; a backed enum is an `enum` of its values (`integer` for an int-backed one); a `DateTimeInterface`, a `DateTime` or a `DateTimeImmutable` (or a subclass, built through `createFromInterface()`) a `date-time` string; an `array` needs `#[ListOf]` or a `@param list<...>` (nullable or `non-empty-` too) of a scalar or a resolvable class; recursion, `mixed`, a pure enum, an untyped array, a variadic parameter, another date interface and a class that can't be instantiated throw as the schema is built. Whatever passes `Validator` must hydrate: an `integer` is a whole float only within an int's range, and a `date`/`date-time` is checked against the calendar. `Schema::sanitize()` does what the official SDKs' transform does, only on what a builder made (a raw schema goes as it is, as the docs say): the keywords the API refuses (bounds, lengths, `multipleOf`, `maxItems`, `minItems` above 1, an unsupported `format`) move into the description as `{minimum: 1, maximum: 500}`, every object gets `additionalProperties: false`, at any depth, and a `oneOf` becomes an `anyOf` (`Validator` reads both). `parse()` checks the reply against the schema as written (`Validator`, which matches a string `enum` or `const` without regard to case, as the docs warn Claude can change it, an exact match first), throws `StructuredOutputException` (`reason`: `refusal`, `max_tokens`, `no_json`, `invalid` with `errors`), reads the last text block, unwraps a `Schema::format()` passed by mistake, and returns `Schema::hydrate()`: the class, or for a schema array the value with its `enum` and `const` strings in their declared case (`Validator::declared()`). Its email and URI checks are loose, since the API checks formats as Claude writes.

**Tool definitions:** `Tools\Tool` builds a tool's `input_schema` from `__invoke()`'s or a closure's parameters through `ClassSchema::parameters()` (the constructor path's property building, over any `ReflectionFunctionAbstract`), and its arguments through `ClassSchema::arguments()`. The name is explicit, or the class's short name in snake case (an anonymous class needs one), checked against the API's `^[a-zA-Z0-9_-]{1,128}$` (`D`, so no trailing newline) as the tool is built; the description is explicit, a `#[Description]` on the class or `__invoke()` (it targets functions and methods too), else the docblock's text before its first tag (the class's, then `__invoke()`'s; inline tags dropped, list items kept on their lines). `fromClass()` reads the definition from the class asked for and runs `instance` (a container's or a double) when given, through the instance's own `__invoke()`, which must take the class's parameter names (checked as the tool is built); it builds no instance before its checks pass, and a closure there throws (`make()` takes it). `options` are the other definition keys, passed as they are (`name` or `description` among them throws); `strict: true` sanitizes the schema in `toArray()`, an `input_schema` of your own too, and empty `properties` go out as an `ArrayObject` (`{}`). An `input_schema` option (an object schema, or it throws) replaces the inferred one, and the handler then gets the input array. `call()` checks the input against the schema as written with `Schema::errors()` (a failure is a `ToolError` listing the errors) and gives enum strings their declared case; `result()` answers an input that isn't an object with `is_error`, and catches only `ToolError` (`is_error: true` with its content, one block put in a list, or its message when the content isn't blocks); any other exception propagates, since its message can hold secrets (a tool runner sets its own rule). It echoes a block's `toolset_name`, and `handles()` never matches a toolset member.

**Stream helpers:** the Messages `StreamResponse` folds every event it reads into a `Responses\Messages\MessageAccumulator` (public, for events read another way: `add()` takes a decoded event), which `usage()`, `model()`, `completed()`, `currentMessage()` and `finalMessage()` read. The fold never throws: an event before `message_start`, a second one, a block that skips an index, a delta for a block that hasn't started and an unknown type are skipped (only `message_stop` counts without a start), so iterating can't fail on it; building the message assumes `message_start`'s envelope, which the API always sends. Deltas append in place (each value taken out of its block before it's added to), so a long answer costs no more than its length. It adds no key the events didn't carry (a `compaction_delta` sets `encrypted_content` only when it has one): `message()` adds only the response's always-present `stop_reason` and `usage` when a stream left them out. A tool call's `input` is its buffered JSON, decoded when the block stops (mid-stream, when it decodes); `toArray()` gives an empty one as an `ArrayObject`. `message_delta`'s stop fields overwrite, the others replace only when not null, and usage counts replace when not null. `finalMessage()` reads the rest of the stream; `finalText()` joins the text blocks with no separator (citation-split blocks carry their spacing; the Python SDK does the same), empty when there's none. The callbacks run before the event is yielded, built only when registered; `onMessage()` gets the accumulator's message at `message_stop` (never `finalMessage()`, which would iterate the stream from inside itself), and a callback that reads the stream throws a `LogicException`. `as(class)` makes a subclass over the same response with the callbacks, hands it the reporting and marks this one reported, and throws once the stream was read; the Laravel wrapper's Messages resource uses it, so a fake's stream gets the wrapper's methods too. `CreateResponse::$stop_reason` is `?string` for the mid-stream snapshot. `tests/Responses/Messages/StreamHelpersTest.php` round-trips every docs response through `CreateStreamedResponse::fake()` and `finalMessage()`, and checks the docs streams' own values.

**Stream completion:** the Messages `StreamResponse` folds `message_start`'s usage with each `message_delta`'s (non-null) counts over it, keeps the model, and calls the factory's `withStreamCompletionHandler()` (carried by `TransporterContract::streamCompletionHandler()`, kept by `withOptions()`) at most once: at `message_stop` (`completed()` true; a handler's exception surfaces), before a mid-stream error is thrown (the handler's exception dropped, so the API's wins), or from `__destruct()` for a stream dropped or never read (swallowed: a destructor can't fail the caller); a clone never reports, and a fatal error skips it. After a server-side fallback, `model()` is the `fallback` block's `to.model`, then the `fallback_message` in the final `usage.iterations`. The wrapper records usage from it.

**Streams:** every stream reader uses the `Responses\Concerns\ReadsStreams` trait: `readLines()` (64 KiB reads, line endings removed, the unread rest kept on the instance so a second iteration continues where the first stopped) for JSONL, `readEvents()` (SSE: `data:` lines joined, dispatched at a blank line or the end of the stream) for event streams. The Messages reader yields every event type except `ping`, and stops at `message_stop` without yielding it; the Completions reader yields only `completion` events, since its DTO needs a completion's keys.

## Code Conventions

- All files use `declare(strict_types=1)`
- No class is `final`: users extend package classes. Response classes have `readonly` properties, private constructors, and static `from()` factories
- The fake traits in `src/Testing/Responses/Concerns` look fixtures up by `self::class`, and the plain `Fakeable` ones return `self`, so a subclass of a response still fakes from its parent's fixture (`tests/Testing/SubclassFakeTest.php`). `src/Testing` is outside PHPStan, so only that test guards it
- `fake()` overrides go through `OverrideStrategy::apply()`: `Merge` matches `array_replace_recursive()` except that a nested item whose `type` differs from the fixture's replaces it whole (`tests/Testing/FakeOverrideTest.php`)
- Responses never drop what the API sent. Every DTO keeps the array it was built from in a `protected readonly array $attributes`, typed with `from()`'s `@param` shape, and `toArray()` returns `array_replace($this->attributes, $known)`: the payload's keys in its order, the typed fields re-serialized, and no key the API didn't send except those `toArray()` already emitted (a replayed compaction block with an extra key is a 400). A key `from()` reads under another name is unset from the stored copy (`content_block`, `message.usage` on `message_start`, the `error` of a batch result that isn't `errored`). An errored batch result's `error` is replaced in place by its flattened form: the API wraps it as `{type: "error", error: {type, message}, request_id}`, and the flattened form is the inner error with every wrapper key but `type` beside it; `from()` takes both forms. A field newer than the 1.8.0 shapes stays nullable and is re-serialized only when the payload has it, so an older payload's `toArray()` gains no key. The `@return` shapes are widened to what PHPStan infers for the `array_replace()`; a `@var` or `array<string, mixed>` on the stored copy breaks them (`tests/Responses/UnknownFieldsTest.php`, `tests/Responses/Messages/DocsExamplesTest.php`)
- An empty `input` on a `tool_use`, `server_tool_use` or `mcp_tool_use` block comes out of `toArray()` as an `ArrayObject`, which encodes as `{}`: the client decodes JSON into arrays, and the API rejects a replayed `"input": []`. The typed `$block->input` stays `[]`, and `from()` turns the `ArrayObject` back into an array, so `from($response->toArray())` and `fake($response->toArray())` keep working
- `MetaInformation` reads every rate-limit family through `rateLimit()`. A header that gains a typed property stays in `custom` too (it isn't added to `$knownHeaders`), since code already reads it there; `toArray()` then has it under its header name and in `custom`. `retry-after` is typed only as whole seconds; an HTTP date stays a string in `custom`
- 100% type coverage is enforced; all parameters, returns, and properties must be typed
- PHPStan runs at max level
- **Never remove PHPDoc type annotations.** Only expand or improve them. The `@param` and `@return` shapes on `from()` and `toArray()` methods are critical for type coverage. When adding new fields, add them to the existing shapes as optional fields. These annotations can be very long; that is expected and correct.
- No debugging statements allowed: `dd`, `dump`, `var_dump`, `ray`, `die`, `print_r`
- Architecture tests enforce namespace dependency boundaries; a resource can't import from transporters, responses can't import from resources, etc.

### Property Naming Conventions

These vary by DTO. Check the actual source before writing tests or examples:

- **CreateResponse**: snake_case (`stop_reason`, `stop_sequence`)
- **Usage DTOs**: camelCase (`inputTokens`, `outputTokens`, `cacheCreationInputTokens`)
- **Content DTOs**: snake_case (`type`, `thinking`, `signature`, `data`, `partial_json`)
- **Streamed response**: snake_case (`content_block_start`, `delta`, `message`, `usage`)
- **CountTokensResponse**: camelCase (`inputTokens`)

## Testing Patterns

Every test file ends in `Test.php`: `phpunit.xml.dist` lists `tests` without a suffix, so PHPUnit's default `Test.php` applies and any other file there is silently skipped. Only `tests/Pest.php` and `tests/Helpers/` (which Pest loads itself) are exempt; a test in `tests/ArchTest.php` fails on any other PHP file without the suffix.

Tests use **Pest** syntax: `test('description', function () { ... })` with `expect()` assertions.

Three mock helpers defined in `tests/Pest.php`:
- `mockClient()` -- mocks transporter for object responses (verifies HTTP method, path, and request body match)
- `mockContentClient()` -- mocks transporter for content string responses
- `mockStreamClient()` -- mocks transporter for streamed responses

### Fixtures

Test fixture functions live in `tests/Helpers/` as PHP files returning arrays:
- `tests/Helpers/Message.php` -- Messages resource fixtures (`messagesCompletion()`, `messagesCompletionWithThinking()`, etc.)
- `tests/Helpers/MessageDocsExamples.php` -- Messages responses from the docs as JSON text, so `{}` and `[]` stay apart; `DocsExamplesTest` round-trips each through `toArray()`
- `tests/Helpers/ModelDocsExamples.php`, `tests/Helpers/BatchDocsExamples.php` -- Models and Message Batches responses from the docs, the same way
- `tests/Helpers/DocsExamples.php` -- the comparison helpers the docs-example tests share (`docsExampleJson()` compares as key-sorted JSON)
- `tests/Helpers/Completion.php` -- Completions resource fixtures
- `tests/Helpers/Batches.php` -- Batches resource fixtures
- `tests/Helpers/Files.php` -- Files resource fixtures
- `tests/Helpers/Models.php` -- Models resource fixtures
- `tests/Helpers/Meta.php` -- Meta/header fixtures

Streaming fixtures are SSE text files in `tests/Helpers/Streams/` (opened with `fopen()` and wrapped in a PSR-7 Stream). `tests/Helpers/MessageStreamDocsExamples.php` holds Messages streams from the docs as SSE text (the raw streams the streaming page shows, and the documented blocks and event payloads composed into events, marked); `StreamDocsExamplesTest` checks that every event's `toArray()` keeps every value its payload sent.

For consumer-facing tests, use `ClientFake` with `CreateResponse::fake()`.

**The fake's toolkit:** `Testable::record()` passes the test resource's return type (by reflection) to `ClientFake::record()`, which answers from a `respondTo()` responder first (a class, a [class, method] pair or a closure, never consumed), then the queue, then, while nothing was ever queued and `preventStrayRequests()` is off, the method's default fake (a stream's from its `CreateStreamedResponse`); a response that doesn't fit the return type throws, naming the call. Responders, the queue and the flags live on the root fake. `ErrorException::fake()` (the `FakeableError` trait: each class's status, type and the errors page's description, one `request-id` in the header and the body) and `TransporterException::fake()` (`FakeableTransportFailure`, a PSR-18 `NetworkExceptionInterface` inside) are in `src/Testing/Exceptions/Concerns`, which the exceptions' arch rule allows. The Pest expectations (`toHaveSent`, `toHaveSentTimes`, `toHaveSentOn`, `toHaveSentInOrder`, `toHaveSentNothing`) are registered by the first fake made while `Pest\Expectation` exists.

**Stream fakes, blocks and the recorder:** `CreateStreamedResponse::fake()` takes a resource, a list of events or a `CreateResponse` (its events derived as the API streams them: `message_start` without the content, the stop, `stop_details`, `container` or `context_management`, and only the input usage; each block a start with it emptied, then a `text_delta` and a `citations_delta` per citation, a `thinking_delta` and a `signature_delta` when signed, one `input_json_delta`, or a threshold compaction's one `compaction_delta`, while a block of another type starts whole; `message_delta` with the stop, `stop_details` and `container` in `delta`, `context_management` beside it, and the usage keys the SDK's delta usage has; the response's own meta as the headers, without its content type), and `BatchResultResponse::fake()` a resource or a list of result lines; both take headers and default to the other fakes' meta headers (`FakesStreamBodies`). `Testing\Blocks` builds content blocks with the docs' example IDs. `Testing\Recorder` is client middleware: it records (while its file is missing, or with `record: true`) by calling `$next` and saving the method, the path, the status, the allowlisted answer headers and the body (JSON decoded as objects, so `{}` survives, only when it encodes back to the same bytes; other UTF-8 text as text; anything else as base64), and replays without calling `$next`, in order, throwing on a different method or path; it never saves a request's headers or body. A 401 while recording puts the cassette back as it was and throws; a 403 is saved, since it can be a real permission error. Its tests record from a Guzzle mock, never the API.
