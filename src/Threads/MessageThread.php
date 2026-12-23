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
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use ArrayObject;
use Closure;
use JsonException;
use LogicException;
use Throwable;
use TypeError;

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
     * The blocks that call a tool, each needing its result in the history.
     */
    private const CALLS = EmptyObjects::CALLS;

    /**
     * What can differ between a request and its replay without explaining a thread the API lost: what the threads page lets
     * change from turn to turn, and what isn't a field of the conversation's own.
     */
    private const FREE = ['messages', 'thread', 'container', 'max_tokens', 'stop_sequences', 'stream', 'metadata', 'service_tier'];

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
     * The reply the next turn continues from, the `system` and `tools` (as JSON) its thread was created with, and the
     * fingerprint of the request that created it, when that thread replaced one the API didn't find.
     *
     * @var array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null}|null
     */
    private ?array $anchor = null;

    /**
     * Which of `system` and `tools` the turn in progress has seen updated.
     *
     * @var array<string, true>
     */
    private array $updatedDuringTurn = [];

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
     * The whole history: every message sent, every reply as it came, and the messages staged for the next turn, each in a
     * request's shape. A request of your own takes `parameters()['messages']`, without what the API refuses to get back.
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
     * unserializes no classes, or JSON. An empty object inside a tool input stays `[]`, and a model with preserved thinking
     * can refuse the thinking after it: keep a conversation with `toArray()` and `restore()`.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array
    {
        return [...$this->fields, 'messages' => array_map(EmptyObjects::plain(...), $this->wholeHistory([...$this->staged, ...($this->deferred ?? [])]))];
    }

    /**
     * Whether a request the API can't thread, or a thread lost twice in a row, goes on without a thread.
     */
    public function continuesUnthreaded(): bool
    {
        return $this->continueUnthreaded;
    }

    /**
     * Whether the history ends in a turn the API handed back unfinished (`pause_turn`, or a threshold compaction that
     * pauses), nothing staged after it: a turn with no messages goes on with it.
     *
     * @internal for the tool runner
     */
    public function isPaused(): bool
    {
        $last = $this->staged === [] ? $this->stored[count($this->stored) - 1] ?? null : null;

        return $last instanceof CreateResponse && in_array($last->stop_reason, ['pause_turn', 'compaction'], true);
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
     * blocks that finished, and the next turn sends them again in a new thread. With structured output or a strict tool
     * it records none of the reply, only what was sent.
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
        $enforcesSchema = self::enforcesSchema(self::overlay($this->fields, $parameters), [...$this->stored, ...$this->staged]);

        return $stream
            ->onEvent(function (CreateStreamedResponse $event) use (&$finished): void {
                if ($event->type === 'content_block_stop') {
                    $finished++;
                }
            })
            ->onEnd(function (StreamResponse $stream) use (&$finished, $createdWith, $enforcesSchema): void {
                $message = $stream->currentMessage();

                try {
                    if ($stream->completed() && $message !== null) {
                        $this->recordReply($message, $createdWith);
                    } elseif ($message !== null) {
                        $this->recordPartialReply($message, $finished, $enforcesSchema);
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

        // the turn in progress was sent with the old ones, and must not put them back as it ends
        foreach ($this->deferred === null ? [] : ['system', 'tools'] as $field) {
            if (array_key_exists($field, $parameters) && $parameters[$field] !== ($this->fields[$field] ?? null)) {
                $this->updatedDuringTurn[$field] = true;
            }
        }

        $this->fields = self::overlay($this->fields, $parameters);
    }

    /**
     * An independent thread with this one's history and fields, which starts a new thread on its first turn; with
     * `$at`, the history's first `$at` messages only, as `messages()` lists them.
     */
    public function fork(?int $at = null): static
    {
        $fork = clone $this;
        $fork->deferred = null;
        $fork->stage($this->deferred ?? []);
        $fork->startNewThread();

        if ($at === null) {
            return $fork;
        }

        $count = count($fork->stored) + count($fork->staged);

        if ($at < 0 || $at > $count) {
            throw new InvalidArgumentException("A fork keeps 0 to {$count} of the thread's messages, {$at} asked for.");
        }

        // the messages after `$at` go, and with them any reply the next turn could have continued from
        $fork->stored = array_slice($fork->stored, 0, $at);
        $fork->staged = array_slice($fork->staged, 0, $at - count($fork->stored));

        return $fork;
    }

    /**
     * The thread's state, for a database as JSON, which `restore()` takes back: its fields (`tools` as their
     * definitions), every message in order with its `role` and `content` (a reply with the rest of the response in
     * `response`, and `partial` when its stream ended early), how many at the end wait for the next turn (`staged`),
     * and how that turn is sent (`next`, `anchor`). An empty object the API needs as `{}` is an `ArrayObject`, so the
     * JSON keeps it. An MCP server's `authorization_token` is left out: give `mcp_servers` again with `update()`, and
     * `continueUnthreaded` when the thread is built.
     *
     * @return array{parameters: array<array-key, mixed>, messages: list<array<array-key, mixed>>, staged: int, next: string, anchor: array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null}|null}
     *
     * @throws LogicException while a turn is in progress
     */
    public function toArray(): array
    {
        $this->assertIdle();

        $fields = $this->fields;

        if (isset($fields['tools'])) {
            $fields['tools'] = self::definitions($fields['tools']);
        }

        return [
            // an MCP server's token is a credential, never kept with the history
            'parameters' => self::withoutTokens($fields),
            'messages' => array_map(self::entry(...), [...$this->stored, ...$this->staged]),
            'staged' => count($this->staged),
            'next' => $this->next,
            'anchor' => $this->anchor,
        ];
    }

    /**
     * Takes back the state `toArray()` gave, in place of this thread's fields and history, and returns the thread: its
     * JSON text, decoded with every empty object kept as `{}`, or the array, from JSON decoded into arrays too (then
     * `{}` comes back where the API needs it: a tool call's empty input, a tool definition's schema). The thread keeps
     * its own `continueUnthreaded`. The JSON text keeps every `{}` inside a tool call's input; an array only the empty input.
     *
     * @param  array<array-key, mixed>|string  $state
     *
     * @throws InvalidArgumentException when the state isn't one `toArray()` gives
     */
    public function restore(array|string $state): static
    {
        $this->assertIdle();

        if (is_string($state)) {
            try {
                $state = EmptyObjects::decode($state);
            } catch (JsonException) {
                $state = null;
            }

            $state = $state instanceof ArrayObject ? $state->getArrayCopy() : $state;

            if (! is_array($state)) {
                throw new InvalidArgumentException("The state isn't a message thread's, as toArray() gives it: its JSON isn't an object.");
            }
        }

        $parameters = $state['parameters'] ?? null;
        // `{}` from JSON text that wasn't PHP's: no fields
        $parameters = $parameters instanceof ArrayObject ? $parameters->getArrayCopy() : $parameters;
        $messages = $state['messages'] ?? null;
        $staged = $state['staged'] ?? null;
        $next = $state['next'] ?? null;
        $anchor = self::anchorOf($state['anchor'] ?? null);

        if (! is_array($parameters) || ! is_array($messages) || ! array_is_list($messages) || ! is_int($staged) || $staged < 0 || $staged > count($messages)
            || ! in_array($next, ['create', 'create_after_not_found', 'unthreaded', 'continue'], true) || ($next === 'continue' && $anchor === null)) {
            throw new InvalidArgumentException("The state isn't a message thread's, as toArray() gives it.");
        }

        $fields = [];

        foreach ($parameters as $key => $value) {
            $fields[(string) $key] = $value;
        }

        self::rejectThreadParameter($fields);
        unset($fields['messages']);

        if (is_array($fields['tools'] ?? null)) {
            $fields['tools'] = array_map(EmptyObjects::anyDefinition(...), $fields['tools']);
        }

        $history = array_map(self::recorded(...), $messages);
        $this->fields = $fields;
        $this->stored = array_slice($history, 0, count($history) - $staged);
        $this->staged = array_slice($history, count($history) - $staged);
        $this->next = $next;
        $this->anchor = $anchor;

        return $this;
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
        return self::comparable($message) === self::comparable($other);
    }

    /**
     * A message as text to compare it by. An empty object reads as an empty list, since a copy that went through JSON or a
     * cache holds one, and it's the same message still.
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $message
     */
    private static function comparable(array|CreateResponse|PartialReply $message): string
    {
        return self::json(EmptyObjects::plain(self::messageParam($message)));
    }

    /**
     * Whether the API says to discard a reply: a refusal, or output that never matched its schema. It stays out of the
     * history, and none of its calls run. What led to a refusal has to change before it's sent again; what led to a
     * failed schema hasn't.
     *
     * @internal for the tool runner and the Laravel package
     */
    public static function discards(CreateResponse $reply): bool
    {
        return in_array($reply->stop_reason, ['refusal', 'schema_enforcement_failed'], true);
    }

    /**
     * A history without what a turn refused partway can't send back: before its last `fallback` block, the refused
     * model's thinking, its tool calls nothing answers (the fallback model never read them, and makes its own) and its
     * server tool calls without a result, as the docs say, and a text block it hadn't begun, which the API refuses empty. Its text and the `fallback` blocks stay where they are.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return list<array<array-key, mixed>>
     */
    public static function withoutRefusedParts(array $messages): array
    {
        $answered = self::answeredCalls($messages);

        return array_map(function (array $message) use ($answered): array {
            $content = ($message['role'] ?? null) === 'assistant' && is_array($message['content'] ?? null) ? array_values($message['content']) : [];
            $boundaries = array_keys(array_filter($content, fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'fallback'));

            if ($boundaries === []) {
                return $message;
            }

            $last = end($boundaries);
            $message['content'] = array_values(array_filter($content, fn (mixed $block, int $index): bool => $index >= $last || ! is_array($block) || match ($block['type'] ?? null) {
                'thinking', 'redacted_thinking', 'connector_text' => false,
                'text' => ($block['text'] ?? null) !== '',
                'tool_use', 'server_tool_use', 'mcp_tool_use' => is_string($block['id'] ?? null) && isset($answered[$block['id']]),
                default => true,
            }, ARRAY_FILTER_USE_BOTH));

            return $message;
        }, $messages);
    }

    /**
     * Takes the history from `$messages`: a list that starts with what was sent keeps the thread, and its own copy of
     * those messages, and stages the rest; any other replaces the history, and the next turn starts a new thread with it.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $messages
     */
    public function setMessages(array $messages): void
    {
        $this->assertIdle();

        $sent = array_map(self::comparable(...), $this->stored);

        if (array_map(self::comparable(...), array_slice($messages, 0, count($sent))) !== $sent) {
            $this->stored = [];
            $this->startNewThread();
        }

        $this->staged = [];
        $this->stage(array_slice($messages, count($this->stored)));
    }

    /**
     * Goes back to what a fork made before holds, its history and its fields; the next turn starts a new thread, or goes
     * without one when this thread has stopped, unless `$threads` says that what stopped it is taken back too.
     *
     * @internal for the tool runner and the Laravel package
     */
    public function rewindTo(self $before, bool $threads = false): void
    {
        $this->assertIdle();
        $this->next = $threads ? $before->next : $this->next;

        $this->fields = $before->fields;
        $this->stored = $before->stored;
        $this->staged = $before->staged;
        $this->startNewThread();
    }

    /**
     * After a turn Claude refused, takes off the history what later turns would send again though they don't give it: the
     * messages still staged (a failed run's tool results, say) or, when the turn gave none of its own (`$resumed`), the
     * paused reply or the unanswered message it sent again. Then back to the first place that takes a user message, where
     * no call is left without its result. The turn's own messages are off already, and the first `$started` ones stay.
     *
     * @internal for the Laravel package's stored conversations
     */
    public function takeBackRefused(bool $resumed, int $started = 0): void
    {
        $this->assertIdle();
        $recorded = [...$this->stored, ...$this->staged];
        $keep = max($started, count($this->stored));
        $last = $keep > $started ? $recorded[$keep - 1] : null;

        if ($keep === count($recorded)) {
            if (! $resumed || $last === null || ($last instanceof CreateResponse && ! in_array($last->stop_reason, ['pause_turn', 'compaction'], true))) {
                return;
            }

            $keep -= self::replyOf($last) === null ? 0 : 1;

            // a paused turn was under way, but nothing answered the message before a compaction's pause or a stream cut off
            while ($keep > $started && ! ($last instanceof CreateResponse && $last->stop_reason === 'pause_turn') && self::replyOf($recorded[$keep - 1]) === null) {
                $keep--;
            }
        }

        while ($keep > $started && ! self::takesUserMessage(array_slice($recorded, 0, $keep))) {
            $keep--;
        }

        $this->rewindTo($this->fork($keep));
    }

    /**
     * Whether a reply's content leaves a call only the server can answer, its result due in the next reply: a server or MCP
     * tool still running, or a call code execution made. A refused model's, before the last `fallback` block, isn't one.
     *
     * @internal for the tool runner
     *
     * @param  array<array-key, mixed>  $content
     */
    public static function waitsForServer(array $content): bool
    {
        $waiting = [];

        foreach ($content as $block) {
            $block = is_array($block) ? $block : [];
            $caller = is_array($block['caller'] ?? null) ? $block['caller']['type'] ?? null : null;
            $id = is_string($block['id'] ?? null) ? $block['id'] : '';

            if (($block['type'] ?? null) === 'fallback') {
                $waiting = [];
            } elseif (in_array($block['type'] ?? null, ['server_tool_use', 'mcp_tool_use'], true) || (($block['type'] ?? null) === 'tool_use' && is_string($caller) && str_starts_with($caller, 'code_execution'))) {
                $waiting[$id] = true;
            } elseif (is_string($block['tool_use_id'] ?? null)) {
                unset($waiting[$block['tool_use_id']]);
            }
        }

        return $waiting !== [];
    }

    /**
     * Whether the API takes a user message after this history: no call of its last assistant message is left without a
     * result. A reply cut off partway goes without such a call, so it takes one.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $recorded
     */
    private static function takesUserMessage(array $recorded): bool
    {
        $after = [];

        foreach (array_reverse($recorded) as $one) {
            $message = self::messageParam($one);

            if (($message['role'] ?? null) !== 'assistant') {
                $after[] = $message;

                continue;
            }

            $content = is_array($message['content'] ?? null) ? $message['content'] : [];
            $calls = [];

            foreach ($content as $block) {
                $type = is_array($block) ? $block['type'] ?? null : null;

                if ($type === 'fallback') {
                    $calls = [];
                } elseif (is_array($block) && $type === 'tool_use' && is_string($block['id'] ?? null)) {
                    $calls[$block['id']] = true;
                }
            }

            return $one instanceof PartialReply || (! self::waitsForServer($content) && array_diff_key($calls, self::answeredCalls($after)) === []);
        }

        return true;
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
     * @return array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null}|null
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
        $this->deferred = $this->updatedDuringTurn = [];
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
     * stored ones and `$pending`, without what a refused model left that can't go back, nor a reply cut off partway's
     * calls that got no result. A system message nothing answered, as when its stream was cut off, goes after the user
     * messages that follow it, since the API refuses a user message right after one.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $pending
     * @return list<array<array-key, mixed>>
     */
    private function wholeHistory(array $pending): array
    {
        $answered = $this->answered();
        $recorded = [...$this->stored, ...$pending];
        $messages = [
            ...array_map(self::sentAgain(...), array_slice($recorded, 0, $answered)),
            ...array_map(self::messageParam(...), array_slice($recorded, $answered)),
        ];
        $results = self::answeredCalls($messages);

        foreach ($messages as $index => $message) {
            if ($recorded[$index] instanceof PartialReply && is_array($message['content'] ?? null)) {
                $messages[$index]['content'] = self::withoutUnanswered($message['content'], $results);
            }
        }

        // a cut reply goes whole when nothing of it is left, or only the note that a fallback model was about to take over
        return self::withSystemAfterUser(array_values(array_filter(self::withoutRefusedParts($messages), fn (array $message, int $index): bool => ! $recorded[$index] instanceof PartialReply
            || ! is_array($message['content'] ?? null)
            || array_filter($message['content'], fn (mixed $block): bool => ! is_array($block) || ($block['type'] ?? null) !== 'fallback') !== [], ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * Each run of system messages directly before user ones moved after them, unless none of it has content (one that only
     * sets the effort can stand anywhere).
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return list<array<array-key, mixed>>
     */
    private static function withSystemAfterUser(array $messages): array
    {
        $ordered = $held = [];

        foreach ($messages as $message) {
            $role = $message['role'] ?? null;

            if ($role === 'system') {
                $held[] = $message;

                continue;
            }

            if ($role !== 'user' || array_filter($held, fn (array $system): bool => ! in_array($system['content'] ?? null, [null, '', []], true)) === []) {
                array_push($ordered, ...$held);
                $held = [];
            }

            $ordered[] = $message;
        }

        return [...$ordered, ...$held];
    }

    /**
     * The IDs of the calls the messages hold a result for.
     *
     * @param  array<array-key, mixed>  $messages
     * @return array<string, true>
     */
    private static function answeredCalls(array $messages): array
    {
        $answered = [];

        foreach ($messages as $message) {
            foreach (is_array($message) && is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (is_array($block) && is_string($block['tool_use_id'] ?? null)) {
                    $answered[$block['tool_use_id']] = true;
                }
            }
        }

        return $answered;
    }

    /**
     * A reply's content without its calls, the server's own included, that no result answers: the API refuses a history
     * that holds one.
     *
     * @param  array<array-key, mixed>  $content
     * @param  array<string, true>  $answered
     * @return list<mixed>
     */
    private static function withoutUnanswered(array $content, array $answered): array
    {
        return array_values(array_filter($content, fn (mixed $block): bool => ! is_array($block)
            || ! in_array($block['type'] ?? null, self::CALLS, true)
            || (is_string($block['id'] ?? null) && isset($answered[$block['id']]))));
    }

    /**
     * Whether a reply was cut short on a tool call nobody will answer (out of tokens, or at a stop sequence, which can
     * keep a call whose input isn't whole): it's recorded as one whose stream ended early is.
     */
    private static function endsOnACutCall(CreateResponse $reply): bool
    {
        if (! in_array($reply->stop_reason, ['max_tokens', 'model_context_window_exceeded', 'stop_sequence'], true)) {
            return false;
        }

        $message = self::messageParam($reply);
        $content = is_array($message['content'] ?? null) ? $message['content'] : [];

        return count(self::withoutUnanswered($content, self::answeredCalls([$message]))) < count($content);
    }

    /**
     * Sends the turn's request, again for as long as the thread recovers from the API's rejection.
     *
     * @template T
     *
     * @param  Closure(array<string, mixed>): T  $send
     * @param  array<string, mixed>  $parameters
     * @return array{T, array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}, replayed_with: string|null}}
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
            $fingerprint = $this->next === 'create_after_not_found' || isset($anchor['replayed_with']) ? self::fingerprint($arguments) : null;

            if ($anchor !== null) {
                unset($arguments['system'], $arguments['tools']);
                $arguments['messages'] = self::withSystemAfterUser(array_map(self::messageParam(...), $this->staged));
                $arguments['thread'] = ['type' => 'continue', 'previous_message_id' => $anchor['id']];
            } else {
                $arguments['messages'] = $this->wholeHistory($this->staged);
            }

            if ($this->isThreading()) {
                $arguments['thread'] ??= ['type' => 'create'];
                $arguments['betas'] = self::withBeta($arguments['betas'] ?? null);
            }

            try {
                return [$send($arguments), [...$createdWith, 'replayed_with' => $this->next === 'create_after_not_found' ? $fingerprint : null]];
            } catch (ErrorException $e) {
                if (! $this->recoversFrom($e, $fingerprint)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * A request's fields as one text to compare, none of them readable in it: the thread's state holds it, and a database
     * can keep that. The history isn't in it, nor what a turn can change without the API losing a thread for it.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function fingerprint(array $arguments): string
    {
        $fields = self::withoutTokens(array_diff_key($arguments, array_flip(self::FREE)));
        ksort($fields);

        return hash('sha256', self::json($fields));
    }

    /**
     * The fields without their MCP servers' tokens: a credential, which can change from turn to turn.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function withoutTokens(array $fields): array
    {
        if (is_array($fields['mcp_servers'] ?? null)) {
            $fields['mcp_servers'] = array_map(fn (mixed $server): mixed => is_array($server) ? array_diff_key($server, ['authorization_token' => true]) : $server, $fields['mcp_servers']);
        }

        return $fields;
    }

    /**
     * Whether the request should go again because the API rejected its thread in a way the thread now adjusts for.
     */
    private function recoversFrom(ErrorException $error, ?string $fingerprint): bool
    {
        $code = $error->getErrorCode();
        $anchor = $this->continuesFrom();

        if ($anchor !== null && in_array($code, self::REPLAY_CODES, true)) {
            $this->next = match (true) {
                $code !== 'thread_not_found' => 'create',
                // the API kept neither the thread nor the one that replaced it, and no change to the request explains it, so
                // it may be unable to keep this one
                $this->continueUnthreaded && $anchor['replayed_with'] !== null && $anchor['replayed_with'] === $fingerprint => 'unthreaded',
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
     * A discarded reply isn't recorded: the API can hold the turn all the same, and a `continue` can't take it back, so the
     * next turn starts a new thread.
     *
     * @param  array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}, replayed_with: string|null}  $createdWith
     */
    private function recordReply(CreateResponse $reply, array $createdWith): void
    {
        if (self::discards($reply)) {
            $this->startNewThread();

            return;
        }

        // a call cut off by the token limit gets no result, and the API refuses a history, or a thread, that waits for one
        $cut = self::endsOnACutCall($reply);
        $this->stored = [...$this->stored, ...$this->staged, $cut ? new PartialReply($reply) : $reply];
        $this->staged = [];

        if ($this->isThreading()) {
            if ($this->next !== 'continue') {
                $this->fields = self::overlay($this->fields, array_diff_key($createdWith['fields'], $this->updatedDuringTurn));
            }

            // a thread keeps one model, so the API doesn't keep a turn a fallback model wrote; one that ends on a cut call
            // has to be sent again without it
            if ($cut || self::isFromAFallbackModel($reply)) {
                $this->startNewThread();
            } else {
                $this->anchor = ['id' => $reply->id, 'created_with' => $createdWith['json'], 'replayed_with' => $createdWith['replayed_with']];
                $this->next = 'continue';
            }
        }

        $this->fields = self::withContainerOf($this->fields, $reply);
    }

    /**
     * Whether a turn's output is held to a schema: structured output (a fallback's own too), or a strict tool, given in
     * `tools` or added along the way by a message, or by a compaction that kept its addition.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $messages
     */
    private static function enforcesSchema(array $fields, array $messages): bool
    {
        foreach ([$fields, ...(is_array($fields['fallbacks'] ?? null) ? $fields['fallbacks'] : [])] as $entry) {
            $outputConfig = is_array($entry) && is_array($entry['output_config'] ?? null) ? $entry['output_config'] : [];

            if (($outputConfig['format'] ?? $fields['output_format'] ?? null) !== null) {
                return true;
            }
        }

        $tools = isset($fields['tools']) ? self::definitions($fields['tools']) : [];

        foreach ($messages as $message) {
            $content = self::messageParam($message)['content'] ?? null;

            foreach (is_array($content) ? $content : [] as $block) {
                $block = is_array($block) ? $block : [];
                $changes = match ($block['type'] ?? null) {
                    'tool_addition' => [$block],
                    'mid_conv_system' => $block['content'] ?? null,
                    'compaction' => $block['tool_changes'] ?? null,
                    default => null,
                };

                foreach (is_array($changes) ? $changes : [] as $change) {
                    $tool = is_array($change) && ($change['type'] ?? null) === 'tool_addition' ? $change['tool'] ?? null : null;
                    $tools[] = is_array($tool) ? $tool['definition'] ?? null : null;
                }
            }
        }

        foreach ($tools as $tool) {
            if (is_array($tool) && ($tool['strict'] ?? false) === true) {
                return true;
            }
        }

        return false;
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
     * text is dropped, since its input or signature is incomplete. With an enforced schema none of it is kept, as the docs
     * say: the output can be short of the schema, or its calls unsafe to run.
     */
    private function recordPartialReply(CreateResponse $snapshot, int $finished, bool $enforcesSchema): void
    {
        $this->startNewThread();

        if (self::discards($snapshot)) {
            return;
        }

        $content = $enforcesSchema ? [] : array_slice($snapshot->content, 0, $finished);
        $unfinished = $enforcesSchema ? null : $snapshot->content[$finished] ?? null;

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
            default => self::comparable($message) === self::comparable($reply),
        };
    }

    /**
     * A recorded message as `toArray()` holds it.
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $recorded
     * @return array<array-key, mixed>
     */
    private static function entry(array|CreateResponse|PartialReply $recorded): array
    {
        $reply = self::replyOf($recorded);

        if ($reply === null) {
            return self::messageParam($recorded);
        }

        $response = $reply->toArray();
        $content = $response['content'] ?? [];
        unset($response['content']);

        return ['role' => 'assistant', 'content' => $content, 'response' => $response, ...($recorded instanceof PartialReply ? ['partial' => true] : [])];
    }

    /**
     * A message of `toArray()`'s back as the thread records it: a reply as its response again.
     *
     * @return array<array-key, mixed>|CreateResponse|PartialReply
     */
    private static function recorded(mixed $entry): array|CreateResponse|PartialReply
    {
        if (! is_array($entry) || ! is_string($entry['role'] ?? null)) {
            throw new InvalidArgumentException("The state isn't a message thread's, as toArray() gives it: a message needs its role.");
        }

        $response = $entry['response'] ?? null;
        $partial = ($entry['partial'] ?? false) === true;
        unset($entry['response'], $entry['partial']);

        if (! is_array($response)) {
            return self::messageParam($entry);
        }

        $attributes = [...$response, 'content' => $entry['content'] ?? []];
        $usage = $attributes['usage'] ?? null;
        $blocks = is_array($attributes['content']) && array_is_list($attributes['content'])
            && array_filter($attributes['content'], fn (mixed $block): bool => ! is_array($block) || ! is_string($block['type'] ?? null)) === [];

        if (! is_string($attributes['id'] ?? null) || ! is_string($attributes['type'] ?? null) || ! is_string($attributes['role'] ?? null) || ! is_string($attributes['model'] ?? null)
            || ! array_key_exists('stop_reason', $attributes) || ($attributes['stop_reason'] !== null && ! is_string($attributes['stop_reason']))
            || ! $blocks || ! is_array($usage) || ! is_int($usage['input_tokens'] ?? null) || ! is_int($usage['output_tokens'] ?? null)) {
            throw new InvalidArgumentException("The state isn't a message thread's, as toArray() gives it: a reply needs its id, type, role, model, stop reason, content blocks and usage.");
        }

        try {
            /** @var array{id: string, type: string, role: string, model: string, stop_sequence?: string|null, usage: array{input_tokens: int, output_tokens: int}, content: array<int, array{type: string}>, stop_reason: string|null} $attributes */
            $reply = CreateResponse::from($attributes, MetaInformation::from([]));
            // a block of a known type but another shape fails as it's sent again, so it fails here
            $reply->toArray();
        } catch (TypeError|\ErrorException $e) {
            throw new InvalidArgumentException("The state isn't a message thread's, as toArray() gives it: a reply doesn't build.", previous: $e);
        }

        return $partial ? new PartialReply($reply) : $reply;
    }

    /**
     * @return array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null}|null
     */
    private static function anchorOf(mixed $anchor): ?array
    {
        $replayedWith = is_array($anchor) ? $anchor['replayed_with'] ?? null : null;

        if (! is_array($anchor) || ! is_string($anchor['id'] ?? null) || ! is_array($anchor['created_with'] ?? null) || ! ($replayedWith === null || is_string($replayedWith))) {
            return null;
        }

        $system = $anchor['created_with']['system'] ?? null;
        $tools = $anchor['created_with']['tools'] ?? null;

        return is_string($system) && is_string($tools)
            ? ['id' => $anchor['id'], 'created_with' => ['system' => $system, 'tools' => $tools], 'replayed_with' => $replayedWith]
            : null;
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
     * A message with each tool call's empty `input` as `{}` (an `ArrayObject`), and `{}` back in the schemas of the tool
     * definitions its blocks carry (`tool_addition`, an MCP listing's `tools`, `tool_changes`): a history from JSON or
     * a cache holds them as `[]`, which the API rejects.
     *
     * @param  array<array-key, mixed>  $message
     * @return array<array-key, mixed>
     */
    private static function withObjectInputs(array $message): array
    {
        $message = self::mapToolCalls($message, fn (mixed $input): mixed => $input === [] ? new ArrayObject : $input);

        if (is_array($message['content'] ?? null)) {
            $message['content'] = array_map(self::withSchemaObjects(...), $message['content']);
        }

        return $message;
    }

    private static function withSchemaObjects(mixed $block): mixed
    {
        if (! is_array($block)) {
            return $block;
        }

        // the runner's tool changes can come inside a mid-conversation system block
        if (($block['type'] ?? null) === 'mid_conv_system' && is_array($block['content'] ?? null)) {
            $block['content'] = array_map(self::withSchemaObjects(...), $block['content']);
        }

        if (is_array($block['tool'] ?? null)) {
            $block['tool'] = EmptyObjects::definition($block['tool']);
        }

        if (($block['type'] ?? null) === 'mcp_tool_listing' && is_array($block['tools'] ?? null)) {
            $block['tools'] = array_map(EmptyObjects::anyDefinition(...), $block['tools']);
        }

        if (is_array($block['tool_changes'] ?? null)) {
            $block['tool_changes'] = array_map(fn (mixed $change): mixed => is_array($change) && is_array($change['tool'] ?? null) ? [...$change, 'tool' => EmptyObjects::definition($change['tool'])] : $change, $block['tool_changes']);
        }

        return $block;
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

        $message['content'] = array_map(fn (mixed $block): mixed => is_array($block) && in_array($block['type'] ?? null, self::CALLS, true) && array_key_exists('input', $block)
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
        // a definition given as an array gets its `{}` back as a `Tool`'s has it, so the request, the thread's record of
        // its tools and a state restored from JSON agree
        return array_map(fn (mixed $tool): mixed => $tool instanceof ToolContract ? $tool->toArray() : EmptyObjects::anyDefinition($tool), is_array($tools) ? array_values($tools) : []);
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
