<?php

declare(strict_types=1);

namespace Anthropic\Middleware;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\RetryableException;
use Anthropic\Responses\Concerns\ReadsReadyBytes;
use Closure;
use Http\Discovery\Psr17Factory;
use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Retries a refused Messages request down a chain of fallback models, as the official SDKs' middleware does:
 *
 * ```php
 * Anthropic::factory()->withMiddleware(new RefusalFallbackMiddleware(['claude-opus-4-8'], state: new FallbackState));
 * ```
 *
 * On `stop_reason: "refusal"`, the next entry's `model` (and its `max_tokens`, `thinking`, `output_config` or `speed`
 * overrides) is merged over the request, and the refusal's `fallback_credit_token` rides along in `best_effort` mode,
 * so the retry isn't billed for the new model's cache writes. The `fallback-credit-2026-07-01` beta goes on every
 * request the middleware handles. The answer gains a `fallback` block at each model boundary and the attempts in
 * `usage.iterations`, as a server-side fallback answers; every `fallback` block is taken out of the history again on
 * later requests, since only the server-side fallback reads them (and its `fallback` parameter stands this middleware
 * down). A `FallbackState` shared by a conversation's requests pins them to the model that answered.
 *
 * A streamed request gets the next model's events spliced onto its stream (`RefusalFallbackStream`): a refusal after
 * output carries on from the refused partial when the API lets it claim one (`fallback_has_prefill_claim`).
 *
 * A request with `speed: fast` that falls back to an entry without `speed`, and gets a 429 or 529 there, is sent once
 * more without `speed`. Message Batches and token counting pass through untouched, as does a request with the
 * server-side `fallback`; one with `fallbacks` throws, since the API would run its own chain. A request continuing a
 * message thread holds only the new messages, so it goes to the pinned model with no refusal handling.
 */
class RefusalFallbackMiddleware
{
    use ReadsReadyBytes;

    public const BETA = 'fallback-credit-2026-07-01';

    /**
     * The entry keys merged into a retry; others are dropped.
     */
    private const OVERRIDES = ['model', 'max_tokens', 'thinking', 'output_config', 'speed'];

    /**
     * The calls of the tools the API runs itself.
     *
     * @internal
     */
    public const SERVER_CALLS = ['server_tool_use', 'mcp_tool_use'];

    /**
     * @var list<array<string, mixed>>
     */
    private readonly array $chain;

    /**
     * Called before each retry with the refused message, the entry and its index.
     *
     * @var (Closure(array<string, mixed>, array<string, mixed>, int): void)|null
     */
    private readonly ?Closure $onFallback;

    /**
     * The arguments come in the official PHP SDK's order.
     *
     * @param  array<int, string|array<string, mixed>>  $fallbacks  model names, or entries with a `model` and overrides of `max_tokens`, `thinking`, `output_config` or `speed`
     * @param  (callable(array<string, mixed>, array<string, mixed>, int): void)|null  $onFallback  called before each retry with the refused message, the entry and its index
     */
    public function __construct(
        array $fallbacks,
        ?callable $onFallback = null,
        private readonly ?FallbackState $state = null,
    ) {
        $chain = [];

        foreach ($fallbacks as $fallback) {
            $entry = is_string($fallback) ? ['model' => $fallback] : $fallback;

            if (! is_string($entry['model'] ?? null) || trim($entry['model']) === '') {
                throw new InvalidArgumentException('Each fallback needs a model.');
            }

            $chain[] = array_intersect_key($entry, array_flip(self::OVERRIDES));
        }

        $this->chain = $chain;
        $this->onFallback = $onFallback === null ? null : $onFallback(...);
    }

    /**
     * @param  Closure(RequestInterface): ResponseInterface  $next
     */
    public function __invoke(RequestInterface $request, Closure $next): ResponseInterface
    {
        if ($this->chain === [] || $request->getMethod() !== 'POST' || ! str_ends_with($request->getUri()->getPath(), '/messages')) {
            return $next($request);
        }

        $body = self::requestBody($request);

        if ($body === null || isset($body['fallback'])) {
            return $next($request);
        }

        // a refused turn's resumption token takes the place of the credit token these retries carry
        if (($body['resumption'] ?? null) instanceof stdClass && ($body['resumption']->type ?? null) === 'enabled') {
            throw new InvalidArgumentException('RefusalFallbackMiddleware can\'t handle a request with `resumption` enabled: send the `fallbacks` parameter for refusals where the API takes it, or leave `resumption` out.');
        }

        if (isset($body['fallbacks'])) {
            throw new InvalidArgumentException('The `fallbacks` parameter runs the API\'s own fallback chain: send it without RefusalFallbackMiddleware, or leave it out.');
        }

        // a thread's `continue` carries only the new messages, which another model can't answer without the history:
        // it goes to the model the conversation is pinned to, and its refusal comes back as it is
        if (self::continuesAThread($body['thread'] ?? null)) {
            $entry = $this->chain[$this->startIndex()] ?? null;

            return $entry === null ? $next($request) : $this->sendHop($request, $next, self::merge($body, $entry), $entry)[0];
        }

        $request = self::withCreditBeta($request->withHeader('Accept-Encoding', 'identity'));
        $body = self::withoutFallbackBlocks($body);
        $index = $this->startIndex();
        $entry = $this->chain[$index] ?? null;
        $attempt = $entry === null ? $body : self::merge($body, $entry);

        // The first attempt goes out as written; a retry carries the token its own refusal minted, or none.
        unset($body['fallback_credit_token']);

        $response = $entry === null
            ? $next(self::withBody($request, $attempt))
            : $this->sendHop($request, $next, $attempt, $entry)[0];

        if (($body['stream'] ?? false) === true) {
            return self::isEventStream($response) ? $this->spliced($request, $next, $response, $body, $attempt, $index) : $response;
        }

        [$response, $message] = self::read($response);

        $model = is_string($attempt['model'] ?? null) ? $attempt['model'] : null;
        $from = $model;
        $refused = [];
        $blocks = $iterations = [];

        while ($message !== null && ($message['stop_reason'] ?? null) === 'refusal') {
            $refused[(string) $model] = true;
            $details = is_array($message['stop_details'] ?? null) ? $message['stop_details'] : [];
            $token = $details['fallback_credit_token'] ?? null;
            $token = is_string($token) && $token !== '' ? $token : null;
            $category = $details['category'] ?? null;

            // A model that refused this request is never asked again, so an entry naming one is skipped.
            do {
                $index++;
            } while ($index < count($this->chain) && isset($refused[$this->chain[$index]['model']]));

            if ($index >= count($this->chain)) {
                break;
            }

            $iterations = [...$iterations, ...self::iterations($message, false, $model)];
            $entry = $this->chain[$index];

            if ($this->onFallback !== null) {
                ($this->onFallback)($message, $entry, $index);
            }

            $response->getBody()->close();
            [$response, $entry] = $this->hop($request, $next, $body, $entry, $token, toolsRan: self::ranServerTools($message['content'] ?? null));

            [$response, $message] = self::read($response);

            if ($message === null) {
                // An error on the fallback, or a retry the transporter will make: the pin stays where it was.
                break;
            }

            // The pin moves once the model has answered, refusal or not.
            if ($this->state !== null) {
                $this->state->index = $index;
            }

            $model = is_string($entry['model']) ? $entry['model'] : $model;
            $to = is_string($message['model'] ?? null) ? $message['model'] : $model;
            $blocks[] = ['type' => 'fallback', 'from' => ['model' => $from], 'to' => ['model' => $to], 'trigger' => ['type' => 'refusal', 'category' => $category]];
            $from = $to;
        }

        // `$from` is the model the last answer names, as its `fallback` block does
        return $blocks === [] ? $response : self::stitch($response, $blocks, $iterations, $from);
    }

    /**
     * Whether a request's `thread` continues one (`{type: continue}`); the thread sends the whole history again on its
     * next turn after a refusal.
     */
    private static function continuesAThread(mixed $thread): bool
    {
        // the body decodes with its objects kept, so `thread` is a stdClass
        return $thread instanceof stdClass && ($thread->type ?? null) === 'continue';
    }

    /**
     * The stream a streamed request is answered with: its events as they come, a fallback's spliced on after a refusal.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $next
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $attempt
     */
    private function spliced(RequestInterface $request, Closure $next, ResponseInterface $response, array $body, array $attempt, int $index): ResponseInterface
    {
        $stream = new RefusalFallbackStream(
            $response,
            $this->chain,
            $index + 1,
            is_string($attempt['model'] ?? null) ? $attempt['model'] : '',
            function (array $entry, ?string $token, array $continuation, int $claimed, bool $toolsRan) use ($request, $next, $body): array {
                try {
                    [$response, , $continuation] = $this->hop($request, $next, $body, $entry, $token, $continuation, $claimed, $toolsRan);
                } catch (ConnectionException|RetryableException) {
                    // A hop that never answered, or that a retry would send again, which can't happen while the stream
                    // is read: the next entry gets the same token.
                    return [null, 0, $continuation];
                }

                if (self::isEventStream($response)) {
                    return [$response, 200, $continuation];
                }

                $response->getBody()->close();

                return [null, $response->getStatusCode(), $continuation];
            },
            function (array $message, array $entry, int $index): void {
                if ($this->onFallback !== null) {
                    ($this->onFallback)($message, $entry, $index);
                }
            },
            function (int $index): void {
                if ($this->state !== null) {
                    $this->state->index = $index;
                }
            },
        );

        return $response->withBody($stream)->withoutHeader('Content-Length');
    }

    /**
     * Sends one retry to an entry, with the refusal's token and, on a stream, the claimed partial as an assistant turn
     * the fallback carries on from. On a 400 for the token, the retry goes without the claim it just made, then without
     * the token, the credit forfeited. Once server tools ran in the refused answer, a retry that starts over runs and bills
     * them again: so the one without the claim goes in `strict` mode, which the API refuses unless the platform redeems
     * only that form (Amazon Bedrock, Google managed), and none goes without the token. A redemption that's only
     * unavailable for now is tried once more, and keeps its token and its claim: a second one is this entry's failure.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $next
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $entry
     * @param  list<stdClass>  $continuation
     * @return array{ResponseInterface, array<string, mixed>, list<stdClass>} the response, the entry a later attempt merges, and the continuation it went with
     */
    private function hop(RequestInterface $request, Closure $next, array $body, array $entry, ?string $token, array $continuation = [], int $claimed = 0, bool $toolsRan = false): array
    {
        [$response, $entry, $rejected] = $this->redeem($request, $next, $body, $entry, $token, $continuation, 'best_effort');

        if ($rejected && $claimed > 0) {
            $response->getBody()->close();
            $continuation = array_slice($continuation, 0, count($continuation) - $claimed);
            [$response, $entry, $rejected] = $this->redeem($request, $next, $body, $entry, $token, $continuation, $toolsRan ? 'strict' : 'best_effort');
        }

        if ($rejected && ! $toolsRan) {
            $response->getBody()->close();
            [$response, $entry] = $this->retry($request, $next, $body, $entry, null, $continuation);
        }

        return [$response, $entry, $continuation];
    }

    /**
     * One retry with the token, sent once more when the API can't check the token for now; and whether it was rejected,
     * so that a simpler retry may do.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $next
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $entry
     * @param  list<stdClass>  $continuation
     * @return array{ResponseInterface, array<string, mixed>, bool}
     */
    private function redeem(RequestInterface $request, Closure $next, array $body, array $entry, ?string $token, array $continuation, string $mode): array
    {
        [$response, $entry] = $this->retry($request, $next, $body, $entry, $token, $continuation, $mode);

        if ($token === null) {
            return [$response, $entry, false];
        }

        [$response, $unavailable] = self::redemptionUnavailable($response);

        if ($unavailable) {
            $response->getBody()->close();
            [$response, $entry] = $this->retry($request, $next, $body, $entry, $token, $continuation, $mode);
            [$response, $unavailable] = self::redemptionUnavailable($response);
        }

        return [$response, $entry, ! $unavailable && $response->getStatusCode() === 400];
    }

    /**
     * Whether the API couldn't check the token for now (a 529; a 400 before), which says nothing against the retry.
     * The response comes back with its body readable again, since it may be the one handed on.
     *
     * @return array{ResponseInterface, bool}
     */
    private static function redemptionUnavailable(ResponseInterface $response): array
    {
        if (! in_array($response->getStatusCode(), [400, 529], true)) {
            return [$response, false];
        }

        $raw = self::arrived($response->getBody());

        return [$response->withBody((new Psr17Factory)->createStream($raw)), str_contains($raw, 'redemption temporarily unavailable')];
    }

    /**
     * Whether an answer's content holds a tool call the API ran itself.
     */
    private static function ranServerTools(mixed $content): bool
    {
        foreach (is_array($content) ? $content : [] as $block) {
            if (is_array($block) && in_array($block['type'] ?? null, self::SERVER_CALLS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One retry: the entry merged over the request (each time, so a `speed` dropped on the way stays dropped), the
     * token, and the continuation as an assistant turn.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $next
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $entry
     * @param  list<stdClass>  $continuation
     * @param  string  $mode  `best_effort` answers at the normal price when the token fails, `strict` with a 400
     * @return array{ResponseInterface, array<string, mixed>}
     */
    private function retry(RequestInterface $request, Closure $next, array $body, array $entry, ?string $token, array $continuation, string $mode = 'best_effort'): array
    {
        $retry = self::merge($body, $entry);

        if ($token !== null) {
            $retry['fallback_credit_token'] = ['token' => $token, 'mode' => $mode];
        }

        if ($continuation !== []) {
            $retry['messages'] = [...(is_array($retry['messages'] ?? null) ? $retry['messages'] : []), (object) ['role' => 'assistant', 'content' => $continuation]];
        }

        return $this->sendHop($request, $next, $retry, $entry);
    }

    private static function isEventStream(ResponseInterface $response): bool
    {
        return $response->getStatusCode() === 200 && str_contains(strtolower($response->getHeaderLine('Content-Type')), 'event-stream');
    }

    /**
     * Sends one attempt, and a fast one that's rate limited or overloaded once more without `speed`, when the entry
     * doesn't ask for fast mode itself: a model without fast mode rejects any `speed`.
     *
     * @param  Closure(RequestInterface): ResponseInterface  $next
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $entry
     * @return array{ResponseInterface, array<string, mixed>} the response, and the entry a later attempt merges
     */
    private function sendHop(RequestInterface $request, Closure $next, array $body, array $entry): array
    {
        $response = $next(self::withBody($request, $body));

        if (array_key_exists('speed', $entry) || ($body['speed'] ?? null) !== 'fast' || ! in_array($response->getStatusCode(), [429, 529], true)) {
            return [$response, $entry];
        }

        // a token the API can't check for now isn't the model's overload: the same request goes again
        [$response, $unavailable] = self::redemptionUnavailable($response);

        if ($unavailable) {
            return [$response, $entry];
        }

        $response->getBody()->close();
        unset($body['speed']);

        return [$next(self::withBody($request, $body)), [...$entry, 'speed' => null]];
    }

    /**
     * The chain entry the request starts at: -1 for the requested model, or the pinned entry.
     */
    private function startIndex(): int
    {
        $index = $this->state->index ?? -1;

        if ($index < -1 || $index >= count($this->chain)) {
            throw new InvalidArgumentException("The fallback state points at entry {$index} of a chain of ".count($this->chain).'; was it shared with another chain?');
        }

        return $index;
    }

    /**
     * Merges an entry over the request: a set field replaces it, null removes it, and `output_config` is patched one
     * field at a time. A `between_tools` thinking setting becomes `disabled` unless the entry sets `thinking`, since
     * the fallback model may not take it.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function merge(array $body, array $entry): array
    {
        if (! array_key_exists('thinking', $entry) && ($body['thinking'] ?? null) instanceof stdClass && ($body['thinking']->type ?? null) === 'between_tools') {
            $body['thinking'] = (object) ['type' => 'disabled'];
        }

        foreach ($entry as $key => $value) {
            if ($key === 'output_config' && is_array($value)) {
                $value = array_filter(
                    [...(array) ($body['output_config'] ?? []), ...$value],
                    fn (mixed $field): bool => $field !== null,
                );
                $value = $value === [] ? null : (object) $value;
            }

            if ($value === null) {
                unset($body[$key]);
            } else {
                $body[$key] = $value;
            }
        }

        return $body;
    }

    /**
     * Takes every `fallback` block out of the assistant turns: the middleware puts them at the front of an answer and,
     * on a stream, in the middle, and only the server-side fallback reads them. What a turn refused partway can't send
     * back goes with them, as the docs say: before the last `fallback` block, the refused model's thinking (the API
     * refuses thinking from both sides of a block that isn't there), its server tool calls without a result and a text
     * block it hadn't begun, which the API refuses empty; and
     * anywhere in the turn, a `tool_use` no `tool_result` answers, which a stream refused in the middle of a call leaves
     * behind. A turn left without content goes too.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function withoutFallbackBlocks(array $body): array
    {
        if (! is_array($body['messages'] ?? null)) {
            return $body;
        }

        $answered = [];

        foreach ($body['messages'] as $message) {
            foreach ($message instanceof stdClass && is_array($message->content ?? null) ? $message->content : [] as $block) {
                if ($block instanceof stdClass && is_string($block->tool_use_id ?? null)) {
                    $answered[$block->tool_use_id] = true;
                }
            }
        }

        $messages = [];

        foreach ($body['messages'] as $message) {
            if ($message instanceof stdClass && ($message->role ?? null) === 'assistant' && is_array($message->content ?? null)) {
                $content = array_values($message->content);
                $boundaries = array_keys(array_filter($content, fn (mixed $block): bool => $block instanceof stdClass && ($block->type ?? null) === 'fallback'));

                if ($boundaries === []) {
                    $messages[] = $message;

                    continue;
                }

                $last = end($boundaries);
                $content = array_values(array_filter($content, fn (mixed $block, int $index): bool => ! $block instanceof stdClass || match ($block->type ?? null) {
                    'fallback' => false,
                    'tool_use' => isset($answered[is_string($block->id ?? null) ? $block->id : '']),
                    'thinking', 'redacted_thinking', 'connector_text' => $index > $last,
                    'text' => $index > $last || ($block->text ?? null) !== '',
                    'server_tool_use', 'mcp_tool_use' => $index > $last || isset($answered[is_string($block->id ?? null) ? $block->id : '']),
                    default => true,
                }, ARRAY_FILTER_USE_BOTH));

                if ($content === []) {
                    continue;
                }

                $message = clone $message;
                $message->content = $content;
            }

            $messages[] = $message;
        }

        $body['messages'] = $messages;

        return $body;
    }

    /**
     * The response with its body readable again, and the message in it when it's a 200 with a JSON message (null
     * otherwise, a stream included).
     *
     * @return array{ResponseInterface, array<string, mixed>|null}
     */
    private static function read(ResponseInterface $response): array
    {
        if ($response->getStatusCode() !== 200 || str_contains(strtolower($response->getHeaderLine('Content-Type')), 'event-stream')) {
            return [$response, null];
        }

        $raw = (string) $response->getBody();
        $response = $response->withBody((new Psr17Factory)->createStream($raw));
        $message = json_decode($raw, true);

        if (! is_array($message) || ! isset($message['stop_reason'])) {
            return [$response, null];
        }

        /** @var array<string, mixed> $message */
        return [$response, $message];
    }

    /**
     * One answer's `usage.iterations` entries, as the stream makes them: its own when it reports them (a compaction, the
     * advisor), else one from its usage. On the answer that served, the last attempt is `fallback_message`, made when it
     * reports none, and every entry names its model.
     *
     * @param  array<string, mixed>  $message
     * @return list<array<array-key, mixed>>
     */
    private static function iterations(array $message, bool $served, ?string $model): array
    {
        $usage = is_array($message['usage'] ?? null) ? $message['usage'] : [];
        $entries = array_values(array_filter(is_array($usage['iterations'] ?? null) ? $usage['iterations'] : [], is_array(...)));
        $attempts = array_keys(array_filter($entries, fn (array $entry): bool => in_array($entry['type'] ?? '', ['', 'message', 'fallback_message'], true)));

        if ($entries === [] || ($served && $attempts === [])) {
            $attempts[] = count($entries);
            $entries[] = array_filter([
                'type' => 'message',
                'model' => $model,
                'input_tokens' => $usage['input_tokens'] ?? 0,
                'output_tokens' => $usage['output_tokens'] ?? 0,
                'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? null,
                'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? null,
            ], fn (mixed $value): bool => $value !== null);
        }

        foreach ($attempts as $index) {
            $entries[$index]['type'] = 'message';
        }

        if ($served) {
            $entries[$attempts[array_key_last($attempts)]]['type'] = 'fallback_message';
        }

        return array_map(fn (array $entry): array => $model === null || isset($entry['model']) ? $entry : [...$entry, 'model' => $model], $entries);
    }

    /**
     * Puts the `fallback` blocks in front of the answer's content and the refused attempts in front of its
     * `usage.iterations`, as a server-side fallback answers. Iterations the answer brought (a compaction, the advisor)
     * are kept, its last attempt marked `fallback_message`; without one, the answer is recorded as that entry. A body that
     * isn't a message passes through.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<array<array-key, mixed>>  $iterations
     */
    private static function stitch(ResponseInterface $response, array $blocks, array $iterations, ?string $model): ResponseInterface
    {
        $raw = (string) $response->getBody();

        try {
            $message = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $response;
        }

        if (! $message instanceof stdClass || ! is_array($message->content ?? null)) {
            return $response;
        }

        $message->content = [...$blocks, ...$message->content];

        $usage = $message->usage ?? null;
        $usage = $usage instanceof stdClass ? $usage : new stdClass;

        /** @var array<string, mixed> $served */
        $served = (array) json_decode($raw, true);
        $usage->iterations = [...$iterations, ...self::iterations($served, true, $model)];
        $message->usage = $usage;

        return $response
            ->withBody((new Psr17Factory)->createStream(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)))
            ->withoutHeader('Content-Length');
    }

    /**
     * The request's JSON body, its top level an array and every nested object a `stdClass`, so an empty `{}` goes out
     * as `{}` again; null when there's no JSON object to read.
     *
     * @return array<string, mixed>|null
     */
    private static function requestBody(RequestInterface $request): ?array
    {
        $stream = $request->getBody();

        if (! $stream->isSeekable()) {
            return null;
        }

        $stream->rewind();
        $raw = $stream->getContents();
        $stream->rewind();

        $body = json_decode($raw);

        /** @var array<string, mixed>|null */
        return $body instanceof stdClass ? get_object_vars($body) : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function withBody(RequestInterface $request, array $body): RequestInterface
    {
        return $request
            ->withBody((new Psr17Factory)->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)))
            ->withoutHeader('Content-Length');
    }

    /**
     * Adds the fallback credit beta to the request's `anthropic-beta`, once.
     */
    private static function withCreditBeta(RequestInterface $request): RequestInterface
    {
        $betas = array_filter(array_map(trim(...), explode(',', $request->getHeaderLine('anthropic-beta'))), fn (string $beta): bool => $beta !== '');

        return $request->withHeader('anthropic-beta', implode(',', array_unique([...$betas, self::BETA])));
    }
}
