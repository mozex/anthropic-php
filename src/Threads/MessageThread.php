<?php

declare(strict_types=1);

namespace Anthropic\Threads;

use Anthropic\Contracts\Resources\MessagesContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use ArrayObject;
use Closure;
use LogicException;
use Throwable;

/**
 * A conversation the API keeps between requests (the `message-threads-2026-08-12` beta), so each turn sends only the
 * messages that are new: the first turn creates the thread under its reply's ID, and each later one continues from the
 * last reply. Create one with `$client->messages()->thread([...])`; it runs one turn at a time.
 *
 * When the API has lost the thread, or it was continued elsewhere, a turn is sent again with the whole history as a new
 * thread. A refused reply isn't recorded, and the next turn starts a new thread; so does a reply a fallback model wrote,
 * since a thread keeps one model. `system` and `tools` can't change once a thread is created.
 */
class MessageThread
{
    /**
     * The beta every threaded request carries.
     */
    public const BETA = 'message-threads-2026-08-12';

    /**
     * A `continue` rejected with one of these is sent again as a `create`.
     */
    private const REPLAY_CODES = ['thread_not_found', 'thread_already_continued', 'thread_continue_in_flight'];

    /**
     * Every field of `create()` but `messages` and `thread`.
     *
     * @var array<string, mixed>
     */
    private array $fields;

    /**
     * The messages that were sent, and each reply as it arrived (a `PartialReply` for a stream that ended early).
     *
     * @var list<array<array-key, mixed>|CreateResponse|PartialReply>
     */
    private array $stored = [];

    /**
     * The messages the next turn sends.
     *
     * @var list<array<array-key, mixed>|CreateResponse|PartialReply>
     */
    private array $staged = [];

    /**
     * How the next turn is sent: creating a thread, creating one after the last was not found, without a thread, or
     * continuing from `$anchor`.
     *
     * @var 'create'|'create_after_not_found'|'unthreaded'|'continue'
     */
    private string $next = 'create';

    /**
     * The reply the next turn continues from, the `system` and `tools` (as JSON) its thread was created with, and
     * whether that thread replaced one the API didn't find.
     *
     * @var array{id: string, created_with: array{system: string, tools: string}, after_not_found: bool}|null
     */
    private ?array $anchor = null;

    /**
     * The messages appended during the turn in progress, or null when no turn is in progress.
     *
     * @var list<array<array-key, mixed>|CreateResponse>|null
     */
    private ?array $deferred = null;

    /**
     * How many messages at the end of `$staged` the turn in progress was given, rather than appended.
     */
    private int $givenToTurn = 0;

    /**
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages` as the start of the history
     * @param  bool  $continueUnthreaded  on a request the API can't thread (`thread_unsupported_request`), or a thread
     *                                    it loses twice in a row, go on without a thread instead of throwing
     */
    public function __construct(
        private readonly MessagesContract $messages,
        array $parameters,
        private readonly bool $continueUnthreaded = false,
    ) {
        self::rejectThreadParameter($parameters);

        $this->stage(self::messageList($parameters['messages'] ?? null));
        unset($parameters['messages']);

        $this->fields = $parameters;
    }

    /**
     * The whole history: every message sent, every reply, and the messages staged for the next turn, as a request's
     * `messages` holds them.
     *
     * @return list<array<array-key, mixed>>
     */
    public function messages(): array
    {
        return array_map(self::messageParam(...), [...$this->stored, ...$this->staged, ...($this->deferred ?? [])]);
    }

    /**
     * The ID of the reply the next turn continues from, or null when the next turn sends the whole history.
     */
    public function previousMessageId(): ?string
    {
        return $this->continuesFrom()['id'] ?? null;
    }

    /**
     * The last reply the thread recorded, or null when the history holds none.
     */
    public function lastMessage(): ?CreateResponse
    {
        return self::replyOf($this->stored[$this->answered() - 1] ?? null);
    }

    /**
     * The thread's fields with `messages` set to the whole history, the parameters `thread()` takes to rebuild it: the
     * answered messages without their cache breakpoints, as a request that sends the history again carries them, and
     * plain arrays only (an empty tool input as `[]`, which a request sends as `{}`), so it survives a cache that
     * unserializes no classes, or JSON.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array
    {
        return [...$this->fields, 'messages' => array_map(self::withPlainInputs(...), $this->wholeHistory([...$this->staged, ...($this->deferred ?? [])]))];
    }

    /**
     * Whether a request the API can't thread, or a thread lost twice in a row, goes on without a thread.
     */
    public function continuesUnthreaded(): bool
    {
        return $this->continueUnthreaded;
    }

    /**
     * Stages messages for the next turn without sending them; each argument is a message, a reply, or a list of them.
     * Messages appended while a turn is in progress are staged when it ends.
     *
     * @param  array<array-key, mixed>|CreateResponse  ...$messages
     */
    public function append(array|CreateResponse ...$messages): void
    {
        $messages = array_merge(...array_map(self::messageList(...), array_values($messages)));

        if ($this->deferred === null) {
            $this->stage($messages);
        } else {
            array_push($this->deferred, ...$messages);
        }
    }

    /**
     * Sends the staged messages, then `$messages` (a message, a reply, or a list), as one turn and returns the reply.
     *
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters  fields of `create()` for this turn only; one set to null is left out
     *
     * @throws LogicException when another turn is in progress, or the turn would change the `system` or `tools` of the
     *                        thread it continues
     */
    public function send(array|CreateResponse|null $messages = null, array $parameters = []): CreateResponse
    {
        $this->startTurn($messages, $parameters);

        try {
            [$reply, $createdWith] = $this->request(fn (array $arguments): CreateResponse => $this->messages->create($arguments), $parameters);
            $this->recordReply($reply, $createdWith);

            return $reply;
        } finally {
            $this->endTurn();
        }
    }

    /**
     * Sends the next turn like `send()` and returns its stream. The turn is in progress until the stream is read to its
     * end, fails, or is dropped (a stream held unread keeps the thread busy); a stream that ends early records the
     * blocks that finished, and the next turn sends them again in a new thread.
     *
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters
     * @return StreamResponse<CreateStreamedResponse>
     */
    public function sendStream(array|CreateResponse|null $messages = null, array $parameters = []): StreamResponse
    {
        $this->startTurn($messages, $parameters);

        try {
            [$stream, $createdWith] = $this->request(fn (array $arguments): StreamResponse => $this->messages->createStreamed($arguments), $parameters);
        } catch (Throwable $e) {
            $this->endTurn();

            throw $e;
        }

        $finished = 0;

        return $stream
            ->onEvent(function (CreateStreamedResponse $event) use (&$finished): void {
                if ($event->type === 'content_block_stop') {
                    $finished++;
                }
            })
            ->onEnd(function (StreamResponse $stream) use (&$finished, $createdWith): void {
                $message = $stream->currentMessage();

                try {
                    if ($stream->completed() && $message !== null) {
                        $this->recordReply($message, $createdWith);
                    } elseif ($message !== null) {
                        $this->recordPartialReply($message, $finished);
                    }
                } finally {
                    $this->endTurn();
                }
            });
    }

    /**
     * Changes the thread's fields for every later turn; one set to null is removed. `system` and `tools` can't change
     * once a turn has created the thread.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(array $parameters): void
    {
        self::rejectThreadParameter($parameters);

        $this->fields = self::overlay($this->fields, $parameters);
    }

    /**
     * An independent thread with this one's history and fields, which starts a new thread on its first turn.
     */
    public function fork(): static
    {
        $fork = clone $this;
        $fork->deferred = null;
        $fork->stage($this->deferred ?? []);
        $fork->startNewThread();

        return $fork;
    }

    /**
     * Whether the next turn is sent on a thread.
     */
    public function isThreading(): bool
    {
        return $this->next !== 'unthreaded';
    }

    /**
     * Sends every later turn without a thread, the whole history each time.
     */
    public function stopThreading(): void
    {
        $this->next = 'unthreaded';
    }

    /**
     * Throws what `send()` with nothing to send would throw before any request: a turn in progress, or a `system` or
     * `tools` the thread it continues wasn't created with.
     *
     * @internal for the tool runner
     *
     * @throws LogicException
     */
    public function assertNextTurnCanBeSent(): void
    {
        $this->assertIdle();
        $this->createdWith($this->fields);
    }

    /**
     * A message or a reply as a request's `messages` holds it.
     *
     * @internal for the tool runner
     *
     * @param  array<array-key, mixed>|CreateResponse  $message
     * @return array<array-key, mixed>
     */
    public static function messageParameter(array|CreateResponse $message): array
    {
        return self::messageParam($message);
    }

    /**
     * Whether two messages are the same in a request.
     *
     * @internal for the tool runner
     *
     * @param  array<array-key, mixed>|CreateResponse  $message
     * @param  array<array-key, mixed>|CreateResponse  $other
     */
    public static function sameMessage(array|CreateResponse $message, array|CreateResponse $other): bool
    {
        return self::json(self::messageParam($message)) === self::json(self::messageParam($other));
    }

    /**
     * Takes the history from `$messages`: a list that starts with what was sent keeps the thread and stages the rest;
     * any other replaces the history, and the next turn starts a new thread with it.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $messages
     */
    public function setMessages(array $messages): void
    {
        $this->assertIdle();

        $sent = array_map(self::messageParam(...), $this->stored);
        $given = array_slice(array_map(self::messageParam(...), $messages), 0, count($sent));

        if (self::json($given) !== self::json($sent)) {
            $this->stored = [];
            $this->startNewThread();
        }

        $this->staged = [];
        $this->stage(array_slice($messages, count($this->stored)));
    }

    private function startNewThread(): void
    {
        if ($this->isThreading()) {
            $this->next = 'create';
            $this->anchor = null;
        }
    }

    /**
     * The anchor the next turn continues from, or null when it sends the whole history.
     *
     * @return array{id: string, created_with: array{system: string, tools: string}, after_not_found: bool}|null
     */
    private function continuesFrom(): ?array
    {
        return $this->next === 'continue' ? $this->anchor : null;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function rejectThreadParameter(array $parameters): void
    {
        if (($parameters['thread'] ?? null) !== null) {
            throw new InvalidArgumentException('A message thread sets `thread` on each request itself.');
        }
    }

    private function assertIdle(): void
    {
        if ($this->deferred !== null) {
            throw new LogicException('Another turn is in progress on this message thread: read its stream to the end, or drop it.');
        }
    }

    /**
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters
     */
    private function startTurn(array|CreateResponse|null $messages, array $parameters): void
    {
        $this->assertIdle();
        self::rejectThreadParameter($parameters);

        $staged = count($this->staged);
        $this->stage(self::messageList($messages));
        $this->givenToTurn = count($this->staged) - $staged;
        $this->retryPartialTurn();
        $this->deferred = [];
    }

    private function endTurn(): void
    {
        // a reply recorded, whole or in part, empties `$staged`, so this takes messages back only from a turn that left none
        array_splice($this->staged, count($this->staged) - $this->givenToTurn);
        $this->givenToTurn = 0;

        $deferred = $this->deferred ?? [];
        $this->deferred = null;
        $this->stage($deferred);
    }

    /**
     * With nothing staged and the history ending in a turn whose stream ended early, stages that turn's messages again,
     * without the part of the reply that arrived.
     */
    private function retryPartialTurn(): void
    {
        $tail = $this->stored[count($this->stored) - 1] ?? null;

        if ($this->staged !== [] || $tail === null || $tail instanceof CreateResponse) {
            return;
        }

        if ($tail instanceof PartialReply) {
            array_pop($this->stored);
        }

        $this->staged = array_splice($this->stored, $this->answered());
    }

    /**
     * How many stored messages were answered: those up to and including the last reply, whole or partial.
     */
    private function answered(): int
    {
        $answered = count($this->stored);

        while ($answered > 0 && self::replyOf($this->stored[$answered - 1]) === null) {
            $answered--;
        }

        return $answered;
    }

    /**
     * The history as a request that sends all of it carries it: the answered messages sent again, then the other
     * stored ones and `$pending`.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $pending
     * @return list<array<array-key, mixed>>
     */
    private function wholeHistory(array $pending): array
    {
        $answered = $this->answered();

        return [
            ...array_map(self::sentAgain(...), array_slice($this->stored, 0, $answered)),
            ...array_map(self::messageParam(...), [...array_slice($this->stored, $answered), ...$pending]),
        ];
    }

    /**
     * Sends the turn's request, again for as long as the thread recovers from the API's rejection.
     *
     * @template T
     *
     * @param  Closure(array<string, mixed>): T  $send
     * @param  array<string, mixed>  $parameters
     * @return array{T, array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}}}
     */
    private function request(Closure $send, array $parameters): array
    {
        while (true) {
            $arguments = self::overlay($this->fields, $parameters);
            $createdWith = $this->createdWith($arguments);

            if (isset($arguments['tools'])) {
                $arguments['tools'] = self::definitions($arguments['tools']);
            }

            $anchor = $this->continuesFrom();

            if ($anchor !== null) {
                unset($arguments['system'], $arguments['tools']);
                $arguments['messages'] = array_map(self::messageParam(...), $this->staged);
                $arguments['thread'] = ['type' => 'continue', 'previous_message_id' => $anchor['id']];
            } else {
                $arguments['messages'] = $this->wholeHistory($this->staged);
            }

            if ($this->isThreading()) {
                $arguments['thread'] ??= ['type' => 'create'];
                $arguments['betas'] = self::withBeta($arguments['betas'] ?? null);
            }

            try {
                return [$send($arguments), $createdWith];
            } catch (ErrorException $e) {
                if (! $this->recoversFrom($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Whether the request should go again because the API rejected its thread in a way the thread now adjusts for.
     */
    private function recoversFrom(ErrorException $error): bool
    {
        $code = $error->getErrorDetails()['error_code'] ?? null;
        $anchor = $this->continuesFrom();

        if ($anchor !== null && in_array($code, self::REPLAY_CODES, true)) {
            $this->next = match (true) {
                $code !== 'thread_not_found' => 'create',
                // the API kept neither the thread nor the one that replaced it, so it may be unable to keep this one
                $anchor['after_not_found'] && $this->continueUnthreaded => 'unthreaded',
                default => 'create_after_not_found',
            };
            $this->anchor = null;

            return true;
        }

        if ($this->isThreading() && $code === 'thread_unsupported_request' && $this->continueUnthreaded) {
            $this->next = 'unthreaded';
            $this->anchor = null;

            return true;
        }

        return false;
    }

    /**
     * The fields the API takes from the thread on a `continue`, as given and as JSON.
     *
     * @param  array<string, mixed>  $fields
     * @return array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}}
     *
     * @throws LogicException when a request with these fields would continue the thread with another `system` or `tools`
     */
    private function createdWith(array $fields): array
    {
        $given = ['system' => $fields['system'] ?? null, 'tools' => $fields['tools'] ?? null];
        $json = ['system' => self::json($given['system']), 'tools' => self::json(isset($given['tools']) ? self::definitions($given['tools']) : null)];

        // a `continue` leaves these fields out, so the API couldn't tell that the turn changes one
        $anchor = $this->continuesFrom();
        $changed = $anchor !== null ? array_keys(array_diff_assoc($json, $anchor['created_with'])) : [];

        if ($changed !== []) {
            throw new LogicException('A thread keeps the `'.implode('` and `', $changed).'` it was created with: start a new thread from `$thread->parameters()` to change them'
                .(in_array('tools', $changed, true) ? ', or add and remove tools on this one with `tool_addition` and `tool_removal` blocks in a `system` message.' : '.'));
        }

        return ['fields' => $given, 'json' => $json];
    }

    /**
     * A refused turn isn't recorded: the API can hold it all the same, and a `continue` can't take it back, so the next
     * turn starts a new thread.
     *
     * @param  array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}}  $createdWith
     */
    private function recordReply(CreateResponse $reply, array $createdWith): void
    {
        if ($reply->stop_reason === 'refusal') {
            $this->startNewThread();

            return;
        }

        $this->stored = [...$this->stored, ...$this->staged, $reply];
        $this->staged = [];

        if ($this->isThreading()) {
            if ($this->next !== 'continue') {
                $this->fields = self::overlay($this->fields, $createdWith['fields']);
            }

            // a thread keeps one model, so the API doesn't keep a turn a fallback model wrote
            if (self::isFromAFallbackModel($reply)) {
                $this->startNewThread();
            } else {
                $this->anchor = ['id' => $reply->id, 'created_with' => $createdWith['json'], 'after_not_found' => $this->next === 'create_after_not_found'];
                $this->next = 'continue';
            }
        }

        $this->fields = self::withContainerOf($this->fields, $reply);
    }

    private static function isFromAFallbackModel(CreateResponse $reply): bool
    {
        foreach ($reply->usage->iterations ?? [] as $iteration) {
            if ($iteration->type === 'fallback_message') {
                return true;
            }
        }

        return false;
    }

    /**
     * The API holds the whole reply or none of it, so the next turn starts a new thread; an unfinished block other than
     * text is dropped, since its input or signature is incomplete.
     */
    private function recordPartialReply(CreateResponse $snapshot, int $finished): void
    {
        $this->startNewThread();

        if ($snapshot->stop_reason === 'refusal') {
            return;
        }

        $content = array_slice($snapshot->content, 0, $finished);
        $unfinished = $snapshot->content[$finished] ?? null;

        if ($unfinished instanceof CreateResponseContent && $unfinished->type === 'text' && ($unfinished->text ?? '') !== '') {
            $content[] = $unfinished;
        }

        $this->stored = [...$this->stored, ...$this->staged];
        $this->staged = [];

        if ($content !== []) {
            $this->stored[] = new PartialReply(CreateResponse::from([...$snapshot->toArray(), 'content' => array_map(fn (CreateResponseContent $block): array => $block->toArray(), $content)], $snapshot->meta()));
        }
    }

    /**
     * Container-bound server tools reject a request that leaves out the container the one before it ran in, so its ID
     * goes on later turns unless the caller named one.
     *
     * @internal for the tool runner
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function withContainerOf(array $fields, CreateResponse $reply): array
    {
        $id = is_string($reply->container['id'] ?? null) ? $reply->container['id'] : null;
        $container = $fields['container'] ?? null;

        return match (true) {
            $id === null => $fields,
            $container === null => [...$fields, 'container' => $id],
            // `+`, so a caller's `'id' => null` doesn't take the place of the reply's
            is_array($container) && ! isset($container['id']) => [...$fields, 'container' => ['id' => $id] + $container],
            default => $fields,
        };
    }

    /**
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $messages
     */
    private function stage(array $messages): void
    {
        foreach ($messages as $message) {
            if (! $this->repeatsLastReply($message)) {
                $this->staged[] = is_array($message) ? self::messageParam($message) : $message;
            }
        }
    }

    /**
     * Whether a message is the last reply again, which the history already holds.
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $message
     */
    private function repeatsLastReply(array|CreateResponse|PartialReply $message): bool
    {
        $reply = self::replyOf($this->staged[count($this->staged) - 1] ?? $this->stored[count($this->stored) - 1] ?? null);

        return match (true) {
            $reply === null => false,
            $message instanceof CreateResponse => $message->id === $reply->id,
            default => self::json(self::messageParam($message)) === self::json(self::messageParam($reply)),
        };
    }

    private static function replyOf(mixed $recorded): ?CreateResponse
    {
        return match (true) {
            $recorded instanceof PartialReply => $recorded->message,
            $recorded instanceof CreateResponse => $recorded,
            default => null,
        };
    }

    /**
     * A recorded message as a request's `messages` holds it: a reply as the assistant turn its content makes (an empty
     * tool input as `{}`, a thinking block with its signature).
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $recorded
     * @return array<array-key, mixed>
     */
    private static function messageParam(array|CreateResponse|PartialReply $recorded): array
    {
        return is_array($recorded)
            ? self::withObjectInputs($recorded)
            : ['role' => 'assistant', 'content' => self::replyOf($recorded)?->toArray()['content'] ?? []];
    }

    /**
     * A message with each tool call's empty `input` as `{}` (an `ArrayObject`): a history from JSON or a cache holds it
     * as `[]`, which the API rejects.
     *
     * @param  array<array-key, mixed>  $message
     * @return array<array-key, mixed>
     */
    private static function withObjectInputs(array $message): array
    {
        return self::mapToolCalls($message, fn (mixed $input): mixed => $input === [] ? new ArrayObject : $input);
    }

    /**
     * @param  array<array-key, mixed>  $message
     * @return array<array-key, mixed>
     */
    private static function withPlainInputs(array $message): array
    {
        return self::mapToolCalls($message, fn (mixed $input): mixed => $input instanceof ArrayObject ? $input->getArrayCopy() : $input);
    }

    /**
     * The message with the `input` of each tool call in its content passed through `$map`.
     *
     * @param  array<array-key, mixed>  $message
     * @param  Closure(mixed): mixed  $map
     * @return array<array-key, mixed>
     */
    private static function mapToolCalls(array $message, Closure $map): array
    {
        if (! is_array($message['content'] ?? null)) {
            return $message;
        }

        $message['content'] = array_map(fn (mixed $block): mixed => is_array($block) && in_array($block['type'] ?? null, ['tool_use', 'server_tool_use', 'mcp_tool_use'], true) && array_key_exists('input', $block)
            ? [...$block, 'input' => $map($block['input'])]
            : $block, $message['content']);

        return $message;
    }

    /**
     * An answered message as a request that sends the history again carries it: without its cache breakpoints, which
     * add up over a conversation past what the API allows. A reply holds none.
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $recorded
     * @return array<array-key, mixed>
     */
    private static function sentAgain(array|CreateResponse|PartialReply $recorded): array
    {
        return is_array($recorded) ? self::withObjectInputs(self::withoutCacheControl($recorded)) : self::messageParam($recorded);
    }

    /**
     * A message, block or tool without its `cache_control`, nor that of the blocks and tools inside it.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function withoutCacheControl(array $value): array
    {
        unset($value['cache_control']);

        // only these keys hold blocks and tools; any other value can be free-form JSON, where the key is no breakpoint
        foreach (['content', 'source', 'tool', 'definition', 'tool_references'] as $key) {
            $nested = $value[$key] ?? null;

            if (is_array($nested) && array_is_list($nested)) {
                $value[$key] = array_map(fn (mixed $item): mixed => is_array($item) ? self::withoutCacheControl($item) : $item, $nested);
            } elseif (is_array($nested)) {
                $value[$key] = self::withoutCacheControl($nested);
            }
        }

        return $value;
    }

    /**
     * @param  mixed  $messages  a message, a reply, or a list of them
     * @return list<array<array-key, mixed>|CreateResponse>
     */
    private static function messageList(mixed $messages): array
    {
        return match (true) {
            $messages instanceof CreateResponse => [$messages],
            ! is_array($messages) => [],
            array_is_list($messages) => array_values(array_filter($messages, fn (mixed $message): bool => is_array($message) || $message instanceof CreateResponse)),
            default => [$messages],
        };
    }

    /**
     * `tools` as the API receives them: a `ToolContract` (a `Tool`) as its definition.
     *
     * @return list<mixed>
     */
    private static function definitions(mixed $tools): array
    {
        return array_map(fn (mixed $tool): mixed => $tool instanceof ToolContract ? $tool->toArray() : $tool, is_array($tools) ? array_values($tools) : []);
    }

    /**
     * @return list<mixed>
     */
    private static function withBeta(mixed $betas): array
    {
        $betas = match (true) {
            is_array($betas) => array_values($betas),
            is_string($betas) && $betas !== '' => [$betas],
            default => [],
        };

        return in_array(self::BETA, $betas, true) ? $betas : [...$betas, self::BETA];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $overrides  one set to null is removed
     * @return array<string, mixed>
     */
    private static function overlay(array $fields, array $overrides): array
    {
        return array_filter([...$fields, ...$overrides], fn (mixed $value): bool => $value !== null);
    }
}
