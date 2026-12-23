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
use Anthropic\Resumption\AutoResume;
use Anthropic\Resumption\AutoResumes;
use Anthropic\Resumption\Turn;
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
 *
 * With Resumable Messages (the `resumption` field, or `Factory::withAutoResume()`), a reply that stopped early can hold a
 * token: `send()` without a message then goes on with it where it stopped, and a message ends that turn there.
 *
 * With the wait tool among its `tools` (async tools), a call answered with a `running` result runs on: `finish()` gives its
 * outcome, which the next turn sends, and each `wait` of Claude's is answered by the thread.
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
    private const FREE = ['messages', 'thread', 'container', 'max_tokens', 'stop_sequences', 'stream', 'metadata', 'service_tier', 'resumption', 'server_timeout_minutes'];

    /**
     * The stops that can cut a reply short, or leave a call in it that nobody will answer.
     */
    private const CUT = ['max_tokens', 'server_timeout', 'model_context_window_exceeded', 'stop_sequence'];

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
     * The reply the next turn continues from, the `system` and `tools` (as JSON) its thread was created with, the
     * fingerprint of the request that created it, when that thread replaced one the API didn't find, and whether its
     * requests carry the resumption beta, since the API refuses a thread a turn with another set of betas.
     *
     * @var array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null, resumption?: true}|null
     */
    private ?array $anchor = null;

    /**
     * What a request that goes on with a paused reply needs besides the thread's own, by the reply's ID: the fields its
     * turn alone was given, its betas among them, and how many messages it was given.
     *
     * @var array<string, array{parameters: array<string, mixed>, given: int}>
     */
    private array $resumes = [];

    /**
     * The calls of the last turn that ran before it was done, by `tool_use` id, with their results and what they pushed: a
     * tool that ran isn't run again when the turn goes on, and its result answers its call when a message ends the turn.
     *
     * @var array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>
     */
    private array $ran = [];

    /**
     * Which of `system` and `tools` the turn in progress has seen updated.
     *
     * @var array<string, true>
     */
    private array $updatedDuringTurn = [];

    /**
     * The fields updated while the turn in progress runs, whatever to: they win over the turn's own when it's resumed.
     *
     * @var array<string, true>
     */
    private array $updatedMeanwhile = [];

    /**
     * How many messages at the start of `$staged` the turn in progress added itself, to answer calls a cut turn left.
     */
    private int $answeredByTurn = 0;

    /**
     * Whether a refusal of the last turn leaves the reply before it alone: the paused turn it went on with is off the
     * history already, or it was a compaction, which goes on with none.
     */
    private bool $tookBack = false;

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
     * What has come of the calls that run on, and no turn has taken yet.
     */
    private RunningCalls $calls;

    /**
     * What the turn in progress took of it, and the history as it was without that and without what the turn was given.
     *
     * @var array{stored: list<array<array-key, mixed>|CreateResponse|PartialReply>, staged: list<array<array-key, mixed>|CreateResponse|PartialReply>, late: array<string, array{result: array<string, mixed>, refused?: true}>, words: bool}|null
     */
    private ?array $taken = null;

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

        $this->calls = new RunningCalls;
        $this->stage(self::messageList($parameters['messages'] ?? null));
        unset($parameters['messages']);

        $this->fields = $parameters;
    }

    public function __clone(): void
    {
        $this->calls = clone $this->calls;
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
     * can refuse the thinking after it: keep a conversation with `toArray()` and `restore()`. They hold no resumption
     * token, so a paused turn ends in them where it stopped, and the results that wait for the next turn are among them.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array
    {
        $stored = $this->stored;
        $pending = [...$this->answersToCutTurn(), ...$this->staged, ...($this->deferred ?? [])];
        $paused = $this->pausedReply();

        // a wait with nothing to tell stays Claude's last word, and a server tool still at work takes no message
        if (($pending !== [] || $this->calls->hasLate() || self::isUnfinished(end($stored))) && ($paused === null || self::hadResumptionOn($paused))) {
            ['stored' => $stored, 'staged' => $pending] = $this->brought() ?? ['stored' => $stored, 'staged' => $pending];
        }

        return [...$this->fields, 'messages' => array_map(EmptyObjects::plain(...), $this->wholeHistory($pending, stored: $stored))];
    }

    /**
     * The calls that run on after their first result, as their `tool_use` blocks: those whose latest result has
     * `status: running`, but for one whose outcome waits for the next turn.
     *
     * @return list<array<array-key, mixed>>
     */
    public function runningCalls(): array
    {
        return array_values($this->calls->running($this->asSent()));
    }

    /**
     * Whether the next turn has something to tell of the calls that run on: anything, or an outcome (`$outcomes`).
     *
     * @internal for the tool runner and the Laravel package
     */
    public function hasResults(bool $outcomes = false): bool
    {
        $sent = $this->isPaused() ? [] : $this->brought()['sent'] ?? [];

        return $outcomes ? RunningCalls::haveOutcome($sent) : $sent !== [];
    }

    /**
     * A call a runner starts, which can end before its reply is in the history.
     *
     * @internal for the tool runner
     */
    public function callStarted(?string $toolUseId): void
    {
        $toolUseId === null ? $this->calls->forgetStarted() : $this->calls->started($toolUseId);
    }

    /**
     * The outcome that waits for a call that can have one result alone, taken out.
     *
     * @internal for the tool runner
     *
     * @return array<string, mixed>|null
     */
    public function takeOutcome(string $toolUseId): ?array
    {
        return $this->calls->takeOutcome($toolUseId);
    }

    /**
     * Whether the history ends in a reply that leaves calls to answer, a `wait` that the thread answers aside.
     *
     * @internal for the tool runner and the Laravel package
     */
    public function leavesCalls(): bool
    {
        return $this->staged === [] && ! $this->takesUserMessage($this->stored);
    }

    /**
     * Whether the next turn answers the last reply by itself: it has something to tell of the calls that run on, or a `wait` to
     * answer.
     *
     * @internal for the tool runner
     */
    public function answersByItself(): bool
    {
        return ! $this->isPaused() && $this->brought() !== null;
    }

    /**
     * The messages as the next turn would send them with what came of the calls that run on.
     *
     * @internal for the tool runner
     *
     * @return list<array<array-key, mixed>>
     */
    public function messagesWithResults(): array
    {
        $brought = $this->hasResults() ? $this->brought() : null;

        return $brought === null ? $this->messages() : array_map(self::messageParam(...), [...$brought['stored'], ...$brought['staged']]);
    }

    /**
     * `withResults()` with what the thread has to tell, over a caller's own copy of its messages.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array{messages: list<array<array-key, mixed>>, sent: array<string, array{result: array<string, mixed>, refused?: true}>}|null
     */
    public function bringTo(array $messages): ?array
    {
        return self::withResults($messages, $this->fields['tools'] ?? null, clone $this->calls);
    }

    /**
     * What a reply answered, as the turn sent it: the history up to it, or all of it when it isn't in it (a stream still to
     * be read, a reply that was discarded).
     *
     * @internal for the tool runner
     *
     * @return list<array<array-key, mixed>>
     */
    public function messagesBefore(mixed $reply): array
    {
        $last = $this->stored[count($this->stored) - 1] ?? null;

        return $reply instanceof CreateResponse && self::replyOf($last) === $reply ? array_map(self::messageParam(...), array_slice($this->stored, 0, -1)) : $this->messages();
    }

    /**
     * Messages kept without a thread, with what came of the calls that run on, as a thread's next turn has them, and the
     * results it took; null when there's nothing to bring.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return array{messages: list<array<array-key, mixed>>, sent: array<string, array{result: array<string, mixed>, refused?: true}>}|null
     */
    public static function withResults(array $messages, mixed $tools, RunningCalls $calls): ?array
    {
        $brought = self::bringing([], $messages, $tools, $calls);

        return $brought === null ? null : ['messages' => array_map(self::messageParam(...), $brought['staged']), 'sent' => $brought['sent']];
    }

    /**
     * What the next turn would bring, null while one is in progress, which has taken it.
     *
     * @return array{stored: list<array<array-key, mixed>|CreateResponse|PartialReply>, staged: list<array<array-key, mixed>|CreateResponse|PartialReply>, sent: array<string, array{result: array<string, mixed>, refused?: true}>, added: bool, words: bool}|null
     */
    private function brought(): ?array
    {
        return $this->deferred !== null ? null : self::bringing($this->stored, [...$this->answersToCutTurn(), ...$this->staged], $this->fields['tools'] ?? null, clone $this->calls);
    }

    /**
     * Ends a call that runs on with its outcome, which the next turn sends: what a tool returns (a string, content blocks,
     * null, or anything as its JSON), or a `ToolError` for one that failed. Several calls, or turns, can go by in between.
     * False, and nothing kept, for a call that has ended or that the thread doesn't know, so a queue may deliver twice.
     */
    public function finish(string $toolUseId, mixed $result = null): bool
    {
        return $this->calls->add($toolUseId, $result, true, $this->asSent());
    }

    /**
     * Tells Claude how far a call that runs on has come, with the next turn: only what the updates before didn't say, and that
     * the work goes on. Those of one call that no turn has taken yet go as one. False as for `finish()`.
     */
    public function progress(string $toolUseId, mixed $output): bool
    {
        return $this->calls->add($toolUseId, $output, false, $this->asSent());
    }

    /**
     * Whether a request the API can't thread, or a thread lost twice in a row, goes on without a thread.
     */
    public function continuesUnthreaded(): bool
    {
        return $this->continueUnthreaded;
    }

    /**
     * Whether the history ends in a turn that can go on where it stopped, nothing staged after it: one that holds a
     * resumption token, or that the API handed back unfinished (`pause_turn`, or a threshold compaction that pauses).
     * `send()` and `sendStream()` without a message go on with it. A stream that was resuming it and ended early changes
     * nothing: the turn goes on from the same place.
     */
    public function isPaused(): bool
    {
        return $this->staged === [] && $this->lastPaused() !== null;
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
     * Sends the staged messages, then `$messages` (a message, a reply, or a list), as one turn and returns the reply. With
     * none, a paused turn goes on where it stopped (`isPaused()`), with the fields it was given: a reply that holds a
     * resumption token can be resumed for 24 hours. What `finish()` and `progress()` gave goes first, but for a paused turn,
     * which goes on without it.
     *
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters  fields of `create()` for this turn only; one set to null is left out
     *
     * @throws LogicException when another turn is in progress, or the turn would change the `system` or `tools` of the
     *                        thread it continues
     */
    public function send(array|CreateResponse|null $messages = null, array $parameters = []): CreateResponse
    {
        $turn = $this->startTurn($messages, $parameters);

        try {
            $reply = $this->request(fn (array $arguments): CreateResponse => $this->messages->create($arguments), $turn);
            $this->recordReply($reply, $turn);

            return $reply;
        } catch (Throwable $e) {
            // the API holds a part of the turn by now, which the thread doesn't
            if ($turn->resumedFrom !== null) {
                $this->startNewThread();
            }

            throw $e;
        } finally {
            $this->endTurn();
        }
    }

    /**
     * Sends the next turn like `send()` and returns its stream. The turn is in progress until the stream is read to its
     * end, fails, or is dropped (a stream held unread keeps the thread busy); a stream that ends early records the
     * blocks that finished, and the next turn sends them again in a new thread. With structured output or a strict tool
     * it records none of the reply, only what was sent. One that was resuming a paused turn and brought nothing new leaves
     * the turn paused.
     *
     * @param  array<array-key, mixed>|CreateResponse|null  $messages
     * @param  array<string, mixed>  $parameters
     * @return StreamResponse<CreateStreamedResponse>
     */
    public function sendStream(array|CreateResponse|null $messages = null, array $parameters = []): StreamResponse
    {
        $turn = $this->startTurn($messages, $parameters);

        try {
            $stream = $this->request(fn (array $arguments): StreamResponse => $this->messages->createStreamed($arguments), $turn);
        } catch (Throwable $e) {
            $this->endTurn();

            throw $e;
        }

        $finished = 0;
        $enforcesSchema = self::enforcesSchema(self::overlay($this->fields, $turn->parameters), [...$this->stored, ...$this->staged]);

        return $stream
            ->onEvent(function (CreateStreamedResponse $event) use (&$finished): void {
                if ($event->type === 'content_block_stop' && $event->incomplete !== true) {
                    $finished++;
                }
            })
            ->onEnd(function (StreamResponse $stream) use (&$finished, $turn, $enforcesSchema): void {
                $message = $stream->currentMessage();

                try {
                    if ($stream->completed() && $message !== null) {
                        $this->recordReply($message, $turn);
                    } elseif ($message !== null) {
                        $this->recordPartialReply($message, $finished, $enforcesSchema, $turn);
                    }
                } finally {
                    $this->endTurn();
                }
            });
    }

    /**
     * Changes the thread's fields for every later turn; one set to null is removed. `system` and `tools` can't change
     * once a turn has created the thread. A paused turn goes on with the fields given here in place of its own.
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

        if ($this->deferred !== null) {
            $this->updatedMeanwhile += array_fill_keys(array_keys($parameters), true);
        }

        $this->fields = self::overlay($this->fields, $parameters);
        // a message ends a paused turn, whose fields then stay as they were
        $id = $this->staged === [] ? $this->lastPaused()?->id : null;

        if ($id !== null && isset($this->resumes[$id])) {
            $this->resumes[$id]['parameters'] = array_diff_key($this->resumes[$id]['parameters'], $parameters);
        }
    }

    /**
     * An independent thread with this one's history and fields, which starts a new thread on its first turn; with
     * `$at`, the history's first `$at` messages only, as `messages()` lists them.
     */
    public function fork(?int $at = null): static
    {
        $fork = clone $this;
        $fork->deferred = $fork->taken = null;
        $fork->tookBack = false;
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
        $fork->ran = $fork->stillRan();
        // a call that ran there gets again what came of it since
        $fork->calls->answeredAnew($fork->asSent(), $this->asSent());
        $fork->calls->goBack($fork->asSent(), $this->asSent(), refused: false);

        return $fork;
    }

    /**
     * The thread's state, for a database as JSON, which `restore()` takes back: its fields (`tools` as their
     * definitions), every message in order with its `role` and `content` (a reply with the rest of the response in
     * `response`, and `partial` when its stream ended early), how many at the end wait for the next turn (`staged`),
     * and how that turn is sent (`next`, `anchor`); for a paused turn also what resuming it takes (`resumes`), and the
     * results of its calls that ran already (`ran`); for calls that run on, what waits to be sent (`late`), and since when
     * Claude has waited (`waiting_since`, a Unix time). An empty object the API needs as `{}` is an `ArrayObject`, so the
     * JSON keeps it; encode it with `JSON_PRESERVE_ZERO_FRACTION`, since the API refuses to resume a turn whose blocks
     * changed, a `1.0` in a tool call's input among them. An MCP server's `authorization_token` is left out: give
     * `mcp_servers` again with `update()`, and `continueUnthreaded` when the thread is built.
     *
     * @return array{parameters: array<array-key, mixed>, messages: list<array<array-key, mixed>>, staged: int, next: string, anchor: array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null, resumption?: true}|null, resumes?: array<string, array{parameters: array<string, mixed>, given: int}>, ran?: array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>, late?: array<string, array{result: array<string, mixed>, refused?: true}>, waiting_since?: int}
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

        $resumes = [];

        // those of the replies the history holds, in its order
        foreach ($this->stored as $reply) {
            if ($reply instanceof CreateResponse && isset($this->resumes[$reply->id])) {
                $kept = $this->resumes[$reply->id];

                if (isset($kept['parameters']['tools'])) {
                    $kept['parameters']['tools'] = self::definitions($kept['parameters']['tools']);
                }

                $resumes[$reply->id] = [...$kept, 'parameters' => self::withoutTokens($kept['parameters'])];
            }
        }

        $ran = $this->stillRan();

        return [
            // an MCP server's token is a credential, never kept with the history
            'parameters' => self::withoutTokens($fields),
            'messages' => array_map(self::entry(...), [...$this->stored, ...$this->staged]),
            'staged' => count($this->staged),
            'next' => $this->next,
            'anchor' => $this->anchor,
            ...($resumes === [] ? [] : ['resumes' => $resumes]),
            ...($ran === [] ? [] : ['ran' => $ran]),
            ...$this->calls->state($this->asSent()),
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
        $this->resumes = self::resumesOf($state['resumes'] ?? null);
        $this->ran = self::ranOf($state['ran'] ?? null);
        $this->calls = RunningCalls::restored($state['late'] ?? null, $state['waiting_since'] ?? null);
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
     * Takes the history from `$messages`: a list that starts with what was sent keeps the thread and stages the rest; any
     * other starts a new thread on the next turn. The thread keeps its own copy of the messages the two start with alike,
     * since only its replies know how they stopped, and what goes on with them.
     *
     * @internal for the tool runner
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $messages
     */
    public function setMessages(array $messages): void
    {
        $this->assertIdle();

        $before = $this->asSent();
        $sent = array_map(self::comparable(...), $this->stored);
        $given = array_map(self::comparable(...), array_slice($messages, 0, count($sent)));

        $kept = 0;

        while ($kept < count($given) && $given[$kept] === $sent[$kept]) {
            $kept++;
        }

        if ($kept < count($sent)) {
            $this->stored = array_slice($this->stored, 0, $kept);
            $this->staged = [];
            $this->ran = $this->stillRan();
            $this->startNewThread();
        }

        $this->staged = [];
        $this->stage(array_slice($messages, count($this->stored)));
        $this->calls->goOnFrom($this->asSent(), $before);
    }

    /**
     * Goes back to what a fork made before holds, its history and its fields; the next turn starts a new thread, or goes
     * without one when this thread has stopped, unless `$threads` says that what stopped it is taken back too. A call that ran
     * there gets again what came of it since, unless Claude refused to go on from that (`$refused`).
     *
     * @internal for the tool runner and the Laravel package
     */
    public function rewindTo(self $before, bool $threads = false, bool $refused = false): void
    {
        $this->assertIdle();
        $history = $this->asSent();
        $this->next = $threads ? $before->next : $this->next;

        $this->fields = $before->fields;
        $this->stored = $before->stored;
        $this->staged = $before->staged;
        $this->resumes = $before->resumes;
        $this->ran = $before->ran;
        $this->tookBack = $before->tookBack;
        $this->calls->goBack($this->asSent(), $history, $refused, $before->calls, $this->ran);
        $this->startNewThread();
    }

    /**
     * After Claude refused to go on with a turn a resumption token had resumed, takes that turn off: the docs say to start
     * it again. Its every part goes, and the messages the first one was given; those appended before it stay.
     *
     * @internal for the tool runner
     */
    public function takeBackPausedTurn(): void
    {
        $this->assertIdle();
        $this->endPausedTurn();
        $this->tookBack = true;
    }

    /**
     * Keeps with the paused turn the fields a run had set on the thread for itself alone, which the request that resumes
     * the turn needs again.
     *
     * @internal for the Laravel package
     *
     * @param  array<string, mixed>  $parameters
     */
    public function keepParameters(array $parameters): void
    {
        $id = $this->lastPaused()?->id;

        if ($id !== null && isset($this->resumes[$id])) {
            $this->resumes[$id]['parameters'] = [...self::keepable($parameters), ...$this->resumes[$id]['parameters']];
        }
    }

    /**
     * Keeps the results of the calls a run started before their turn was done, and what those calls pushed; only those of
     * calls the history still holds without a result, in a turn that can go on, or was cut with resumption on.
     *
     * @internal for the tool runner
     *
     * @param  array<string, array<string, mixed>>  $results  by `tool_use` id
     * @param  array<string, list<array<array-key, mixed>>>  $pushed
     */
    public function keepRan(array $results, array $pushed): void
    {
        foreach ($this->unansweredCalls() as $call) {
            $id = is_string($call['id'] ?? null) ? $call['id'] : '';

            if (isset($results[$id])) {
                $this->ran[$id] = ['result' => $results[$id], 'pushed' => $pushed[$id] ?? []];
            }
        }
    }

    /**
     * @internal for the tool runner
     *
     * @return array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>
     */
    public function ran(): array
    {
        return $this->ran;
    }

    /**
     * Takes off a last reply that is only good to be sent again, and stages what it answered, as `send()` without a message
     * does.
     *
     * @internal for the tool runner
     */
    public function dropCutReply(): void
    {
        $this->assertIdle();
        $this->retryPartialTurn();
    }

    /**
     * What finishes turns by itself on the client behind these messages, null when nothing does.
     *
     * @internal for the tool runner
     */
    public static function autoResumeOf(MessagesContract $messages): ?AutoResume
    {
        return $messages instanceof AutoResumes ? $messages->autoResume() : null;
    }

    /**
     * `create()`'s parameters, their messages ending in a paused reply, as the request that goes on with it sends them: with
     * its token, or with resumption off when it has none, since the API goes on with a turn that enabled it only by a token.
     *
     * @internal for the tool runner and the Laravel package
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public static function goingOn(array $parameters, CreateResponse $paused): array
    {
        $token = $paused->resumptionToken();

        if ($token === null && ! self::hadResumptionOn($paused) && ! self::pausedWithoutToken($paused, $parameters['resumption'] ?? null)) {
            return $parameters;
        }

        if ($token !== null) {
            $messages = array_values(array_filter(is_array($parameters['messages'] ?? null) ? $parameters['messages'] : [], is_array(...)));
            $parameters = [...self::withContainerOf($parameters, $paused, latest: true), 'messages' => self::withLastTurnJoined($messages)];
        }

        // after the messages, since Vertex AI can miss the prompt cache when it comes before them
        unset($parameters['resumption']);

        return [...$parameters, 'resumption' => $token === null ? ['type' => 'disabled'] : ['type' => 'enabled', 'token' => $token]];
    }

    /**
     * A history whose last assistant messages in a row are one, as the API takes the turn that a token resumes; none of it
     * goes when no block of the turn was complete.
     *
     * @param  list<array<array-key, mixed>>  $messages
     * @return list<array<array-key, mixed>>
     */
    private static function withLastTurnJoined(array $messages): array
    {
        $content = [];

        while ($messages !== [] && ($messages[count($messages) - 1]['role'] ?? null) === 'assistant') {
            $content = [...self::blocks(array_pop($messages)), ...$content];
        }

        return $content === [] ? $messages : [...$messages, ['role' => 'assistant', 'content' => $content]];
    }

    /**
     * A message's content blocks, a text one for content that's text.
     *
     * @param  array<array-key, mixed>  $message
     * @return list<mixed>
     */
    private static function blocks(array $message): array
    {
        $content = $message['content'] ?? null;

        return match (true) {
            is_array($content) => array_values($content),
            is_string($content) && $content !== '' => [['type' => 'text', 'text' => $content]],
            default => [],
        };
    }

    /**
     * After a turn Claude refused, takes off the history what later turns would send again though they don't give it: the
     * messages still staged (a failed run's tool results, say) or, when the turn gave none of its own (`$resumed`), the
     * paused reply or the unanswered message it sent again. Then back to the first place that takes a user message, where
     * no call is left without its result. The turn's own messages are off already, a paused turn a token had resumed too,
     * and the first `$started` ones stay.
     *
     * @internal for the Laravel package's stored conversations
     */
    public function takeBackRefused(bool $resumed, int $started = 0): void
    {
        $this->assertIdle();
        $tookBack = $this->tookBack;

        // a history gone back to since still has the turn the token was for
        if ($resumed && ! $tookBack && $this->staged === [] && count($this->stored) > $started && $this->lastPaused()?->resumptionToken() !== null) {
            $this->endPausedTurn();
            $tookBack = true;
        } elseif ($resumed && ! $tookBack && $this->staged === [] && count($this->stored) > $started && $this->lastPaused() !== null && self::isOnlyRetried($this->stored[count($this->stored) - 1])) {
            // what a dropped stream brought goes with the pause it was going on from
            array_pop($this->stored);
        }

        $recorded = [...$this->stored, ...$this->staged];
        $keep = max($started, count($this->stored));
        $last = $keep > $started ? $recorded[$keep - 1] : null;

        if ($keep === count($recorded)) {
            if (! $resumed || $last === null) {
                return;
            }

            // a whole reply stands, once it isn't left waiting for the results that were refused, and so does any before a
            // turn that is off already
            if (! $last instanceof CreateResponse || ((self::isPausedAt($last) || self::isOnlyRetried($last)) && ! $tookBack)) {
                $keep -= self::replyOf($last) === null ? 0 : 1;

                // a paused turn was under way, but nothing answered the message before a compaction's pause or a stream cut off
                while ($keep > $started && ! ($last instanceof CreateResponse && $last->stop_reason === 'pause_turn') && self::replyOf($recorded[$keep - 1]) === null) {
                    $keep--;
                }
            }
        }

        while ($keep > $started && ! $this->takesUserMessage(array_slice($recorded, 0, $keep))) {
            $keep--;
        }

        if ($keep < count($recorded)) {
            $this->rewindTo($this->fork($keep), refused: true);
        }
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
     * Whether the API takes a user message after this history: no call of its last assistant turn is left without a
     * result, but for a `wait`, which the thread answers. A turn that ended unfinished goes without such a call, so it takes
     * one.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $recorded
     */
    private function takesUserMessage(array $recorded): bool
    {
        $after = [];
        $answersWaits = self::answersWaits($this->fields['tools'] ?? null);

        for ($end = count($recorded) - 1; $end >= 0; $end--) {
            $one = $recorded[$end];
            $message = self::messageParam($one);

            if (($message['role'] ?? null) !== 'assistant') {
                $after[] = $message;

                continue;
            }

            // every part of the turn, one resumed by hand among them
            for ($content = []; $end >= 0 && (self::messageParam($recorded[$end])['role'] ?? null) === 'assistant'; $end--) {
                $content = [...self::blocks(self::messageParam($recorded[$end])), ...$content];
            }

            $calls = [];

            foreach ($content as $block) {
                $type = is_array($block) ? $block['type'] ?? null : null;

                if ($type === 'fallback') {
                    $calls = [];
                } elseif (is_array($block) && $type === 'tool_use' && is_string($block['id'] ?? null) && ! ($answersWaits && RunningCalls::isWait($block))) {
                    $calls[$block['id']] = true;
                }
            }

            return self::isUnfinished($one) || (! self::waitsForServer($content) && array_diff_key($calls, self::answeredCalls($after)) === []);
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
     * The reply a turn without a message goes on with, a stream that was resuming it cut off since or not; whatever is staged.
     */
    private function lastPaused(): ?CreateResponse
    {
        $last = count($this->stored) - 1;
        $reply = $this->stored[self::isOnlyRetried($this->stored[$last] ?? null) ? $last - 1 : $last] ?? null;

        return $reply instanceof CreateResponse && self::isPausedAt($reply) ? $reply : null;
    }

    /**
     * Whether a turn without a message takes this reply off and sends what it answered again: a stream's that ended early,
     * or one cut with resumption on and no token to go on by, from which the API takes a user message only.
     */
    private static function isOnlyRetried(mixed $reply): bool
    {
        return $reply instanceof PartialReply || ($reply instanceof CreateResponse && ! self::isPausedAt($reply) && self::hadResumptionOn($reply));
    }

    /**
     * Whether a reply that stopped early was asked for with resumption on: a block it was cut in isn't in its content then,
     * so every call there is whole.
     */
    private static function hadResumptionOn(CreateResponse $reply): bool
    {
        return $reply->stop_details?->resumption !== null;
    }

    /**
     * The paused reply the history ends in, nothing after it.
     */
    private function pausedReply(): ?CreateResponse
    {
        $last = $this->staged === [] ? $this->stored[count($this->stored) - 1] ?? null : null;

        return $last instanceof CreateResponse && self::isPausedAt($last) ? $last : null;
    }

    private static function isPausedAt(CreateResponse $reply): bool
    {
        return $reply->resumptionToken() !== null || in_array($reply->stop_reason, ['pause_turn', 'compaction'], true);
    }

    /**
     * Whether a reply was cut short, or paused with resumption on: a message after it ends its turn there. A paused turn
     * without resumption takes none, since the server is still working on it.
     */
    private static function isUnfinished(mixed $reply): bool
    {
        return $reply instanceof PartialReply || ($reply instanceof CreateResponse && (
            $reply->resumptionToken() !== null
            || in_array($reply->stop_reason, self::CUT, true)
            || ($reply->stop_reason === 'pause_turn' && self::hadResumptionOn($reply))
        ));
    }

    /**
     * Where the last assistant turn starts among the stored messages: its replies in a row, one resumed by hand after the
     * other.
     */
    private function lastTurnAt(): int
    {
        $start = count($this->stored);

        while ($start > 0 && self::replyOf($this->stored[$start - 1]) !== null) {
            $start--;
        }

        return $start;
    }

    /**
     * The calls the last turn left without a result, whole ones that a result can still answer: in a turn that stopped early
     * with resumption on, those no refused model made, and none that code execution did, which goes with its code.
     *
     * @return list<array<array-key, mixed>>
     */
    private function unansweredCalls(): array
    {
        $turn = array_slice($this->stored, $this->lastTurnAt());

        if ($turn === [] || ! self::isUnfinished($turn[count($turn) - 1]) || ! self::isWhole($turn)) {
            return [];
        }

        $answered = self::answeredCalls(array_map(self::messageParam(...), $this->staged));
        $calls = [];

        foreach ($turn as $reply) {
            foreach (self::blocks(self::messageParam($reply)) as $block) {
                $type = is_array($block) ? $block['type'] ?? null : null;

                if ($type === 'fallback') {
                    $calls = [];
                } elseif (is_array($block) && $type === 'tool_use' && ! self::isFromCode($block) && ! isset($answered[is_string($block['id'] ?? null) ? $block['id'] : ''])) {
                    $calls[] = $block;
                }
            }
        }

        return $calls;
    }

    /**
     * What ran of the calls the last turn holds without a result: one of a part that's off the history can come back from the
     * same pause with another input.
     *
     * @return array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>
     */
    private function stillRan(): array
    {
        return array_intersect_key($this->ran, array_flip(array_filter(array_column($this->unansweredCalls(), 'id'), is_string(...))));
    }

    /**
     * @param  array<array-key, mixed>  $call
     */
    private static function isFromCode(array $call): bool
    {
        $caller = is_array($call['caller'] ?? null) ? $call['caller']['type'] ?? null : null;

        return is_string($caller) && str_starts_with($caller, 'code_execution');
    }

    /**
     * What answers the calls a cut turn left, ahead of the message that ends it: the results of those that ran, with what
     * they pushed, and an error for the others, which the docs ask for. A `wait` gets an answer of its own, and a call that
     * ended since its outcome, as the turn takes them (`bringing()`).
     *
     * @return list<array<array-key, mixed>>
     */
    private function answersToCutTurn(): array
    {
        $results = $pushed = [];

        foreach ($this->unansweredCalls() as $call) {
            $id = is_string($call['id'] ?? null) ? $call['id'] : '';

            if (! isset($this->ran[$id]) && ($this->calls->has($id) || (RunningCalls::isWait($call) && self::answersWaits($this->fields['tools'] ?? null)))) {
                continue;
            }

            $results[] = $this->ran[$id]['result'] ?? [
                'type' => 'tool_result', 'tool_use_id' => $id, 'content' => 'Not run: the reply was cut short before its tool calls could run.', 'is_error' => true,
                ...(is_string($call['toolset_name'] ?? null) ? ['toolset_name' => $call['toolset_name']] : []),
            ];
            array_push($pushed, ...($this->ran[$id]['pushed'] ?? []));
        }

        return $results === [] ? [] : [['role' => 'user', 'content' => $results], ...$pushed];
    }

    private function endPausedTurn(): void
    {
        $history = $this->asSent();

        // what a later part brought before it was dropped, or cut for good, goes first
        if ($this->lastPaused() !== null && self::isOnlyRetried($this->stored[count($this->stored) - 1])) {
            array_pop($this->stored);
        }

        for ($given = 0; $given === 0 && ($reply = $this->stored[count($this->stored) - 1] ?? null) instanceof CreateResponse && self::isPausedAt($reply);) {
            array_pop($this->stored);
            $given = $this->resumes[$reply->id]['given'] ?? 0;
            unset($this->resumes[$reply->id]);
            array_splice($this->stored, max(0, count($this->stored) - $given));
        }

        $this->calls->goBack($this->asSent(), $history, refused: true);
        $this->startNewThread();
    }

    /**
     * The fields of a turn alone that go again as it's resumed: all but what a resuming request sets itself, and what the
     * API takes from no such request.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function keepable(array $parameters): array
    {
        return array_diff_key($parameters, ['messages' => true, 'thread' => true, 'resumption' => true, 'compaction' => true, 'fallback_credit_token' => true]);
    }

    /**
     * The anchor the next turn continues from, or null when it sends the whole history.
     *
     * @return array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null, resumption?: true}|null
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
    private function startTurn(array|CreateResponse|null $messages, array $parameters): SentTurn
    {
        $this->assertIdle();
        self::rejectThreadParameter($parameters);

        $staged = count($this->staged);
        $this->stage(self::messageList($messages));
        $this->givenToTurn = count($this->staged) - $staged;

        // a token given among the fields is for the turn the thread was at, which a message ends
        if ($this->stored !== [] && $this->staged !== []) {
            $this->fields = self::withoutToken($this->fields);
        }

        // a compaction summarizes a reply cut for good, and ends a turn as a message does
        $compacts = ($parameters['compaction'] ?? $this->fields['compaction'] ?? null) !== null;

        if (! $compacts || ! end($this->stored) instanceof CreateResponse) {
            $this->retryPartialTurn();
        }

        $paused = $compacts ? null : $this->pausedReply();
        $answers = $this->staged === [] && ! $compacts ? [] : $this->answersToCutTurn();
        $own = array_slice($this->staged, 0, count($this->staged) - $this->givenToTurn);
        $this->staged = [...$answers, ...$this->staged];
        $this->answeredByTurn = count($answers);
        $this->taken = null;

        if ($paused === null && ! $compacts) {
            $this->takeResults(self::overlay($this->fields, $parameters)['tools'] ?? null, $own);
        }

        $this->deferred = $this->updatedDuringTurn = $this->updatedMeanwhile = [];
        $this->tookBack = $compacts;

        return new SentTurn($this->fields, $paused === null ? $parameters : $this->resuming($paused, $parameters), $paused);
    }

    /**
     * Puts what came of the running calls, and the answers to Claude's waits, in the messages of the turn that starts.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $own  the staged messages the turn wasn't given
     */
    private function takeResults(mixed $tools, array $own): void
    {
        $brought = self::bringing($this->stored, $this->staged, $tools, $this->calls);

        if ($brought === null) {
            return;
        }

        // the API has the reply that is left out
        if (array_filter(array_slice($this->stored, count($brought['stored'])), self::isAssistant(...)) !== []) {
            $this->startNewThread();
        }

        $this->taken = ['stored' => $this->stored, 'staged' => $own, 'late' => $brought['sent'], 'words' => $brought['words']];
        $this->calls->take($brought['sent']);
        ['stored' => $this->stored, 'staged' => $this->staged] = $brought;
        $this->answeredByTurn += $brought['added'] ? 1 : 0;
    }

    /**
     * The history as the next request sends it with what came of the running calls: the messages after the last reply that
     * goes out, with the results in their places. A reply of which nothing would go out, an empty one say, is left out then,
     * as the docs ask, and the messages it answered are sent again. Null when there's nothing to bring.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $stored
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $pending  the messages after them
     * @return array{stored: list<array<array-key, mixed>|CreateResponse|PartialReply>, staged: list<array<array-key, mixed>|CreateResponse|PartialReply>, sent: array<string, array{result: array<string, mixed>, refused?: true}>, added: bool, words: bool}|null
     */
    private static function bringing(array $stored, array $pending, mixed $tools, RunningCalls $calls): ?array
    {
        $recorded = [...$stored, ...$pending];
        $end = count($recorded);

        while ($end > 0 && ! self::isAssistant($recorded[$end - 1])) {
            $end--;
        }

        // every part of the last turn
        for ($start = $end; $start > 0 && self::isAssistant($recorded[$start - 1]);) {
            $start--;
        }

        $turn = array_slice($recorded, $start, $end - $start);
        $content = array_merge(...array_map(fn (array|CreateResponse|PartialReply $part): array => self::blocks(self::messageParam($part)), $turn));
        $waits = RunningCalls::waitsOf($content, array_map(self::messageParam(...), array_slice($recorded, $end)));

        // a turn cut without resumption goes without its calls
        if ($waits['ids'] !== [] && ((self::isUnfinished(end($turn)) && ! self::isWhole($turn)) || ! self::answersWaits($tools))) {
            $waits['ids'] = [];
        }

        if ($waits['ids'] === [] && ! $calls->hasLate()) {
            return null;
        }

        $sent = self::withoutRefusedParts(self::ended($recorded, array_map(self::messageParam(...), $recorded)));
        $goes = array_merge(...array_map(self::blocks(...), array_slice($sent, $start, $end - $start)));

        // no message follows a turn a server tool paused: what came waits for the turn after it
        if (self::waitsForServer($goes) && ! in_array('tool_use', array_column(array_filter($goes, is_array(...)), 'type'), true)) {
            return null;
        }

        $calls->keepOnly($sent);

        if ($waits['ids'] === [] && ! $calls->hasLate()) {
            return null;
        }

        for ($from = $end; $calls->hasLate() && $from > 0 && ! (self::isAssistant($recorded[$from - 1]) && self::goesOut($recorded[$from - 1], $sent[$from - 1]));) {
            $from--;
        }

        $held = $waits['alone'] && ! self::waitsForServer($content);

        // the part of the turn that is left out has no wait, those before it can
        if ($from <= $start && $from < $end) {
            $waits['ids'] = [];
        }

        $next = array_values(array_filter(array_slice($recorded, $from), fn (array|CreateResponse|PartialReply $one): bool => $from === $end || ! self::isAssistant($one)));
        $messages = array_map(self::messageParam(...), $next);
        $brought = $calls->compose(array_slice($sent, 0, $from), $messages, $waits['ids'], $held);

        // a reply is left out for a result alone
        if ($from < $end && $brought['sent'] === []) {
            return null;
        }

        $composed = [];

        foreach ($brought['messages'] as $index => $message) {
            $given = $index - ($brought['added'] ? 1 : 0);
            // one that nothing was put in stays the thread's own, a reply with its response
            $composed[] = $given >= 0 && $messages[$given] === $message ? $next[$given] : $message;
        }

        $kept = min($from, count($stored));

        return [
            'stored' => array_slice($stored, 0, $kept),
            'staged' => [...array_slice($recorded, $kept, $from - $kept), ...$composed],
            'sent' => $brought['sent'],
            'added' => $brought['added'],
            'words' => RunningCalls::holdsWords($messages),
        ];
    }

    /**
     * Whether a reply is still there once what can't go back is left out of it.
     *
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $reply
     * @param  array<array-key, mixed>  $sent  as a request has it
     */
    private static function goesOut(array|CreateResponse|PartialReply $reply, array $sent): bool
    {
        return array_filter(self::blocks($sent), fn (mixed $block): bool => ! self::isUnfinished($reply) || ! is_array($block) || ($block['type'] ?? null) !== 'fallback') !== [];
    }

    /**
     * @param  array<array-key, mixed>|CreateResponse|PartialReply  $recorded
     */
    private static function isAssistant(array|CreateResponse|PartialReply $recorded): bool
    {
        return ! is_array($recorded) || ($recorded['role'] ?? null) === 'assistant';
    }

    /**
     * Whether a turn that stopped early was asked for with resumption on, so that its calls are whole.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $turn
     */
    private static function isWhole(array $turn): bool
    {
        return array_filter($turn, fn (mixed $reply): bool => $reply instanceof CreateResponse && self::hadResumptionOn($reply)) !== [];
    }

    /**
     * Whether the thread answers Claude's waits: its `tools` have the wait tool.
     */
    private static function answersWaits(mixed $tools): bool
    {
        return RunningCalls::canWait(self::definitions($tools));
    }

    /**
     * The history and what is staged, each reply without what can't go back: the calls that can still take a result.
     *
     * @return list<array<array-key, mixed>>
     */
    private function asSent(): array
    {
        $recorded = [...$this->stored, ...$this->staged, ...($this->deferred ?? [])];

        return self::withoutRefusedParts(self::ended($recorded, array_map(self::messageParam(...), $recorded)));
    }

    /**
     * The fields for this turn alone of one that goes on with a paused reply: those its turn was given, under this call's;
     * the reply's container, which the API wants the latest of; and its token, or resumption off when it has none.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function resuming(CreateResponse $paused, array $parameters): array
    {
        $given = is_array($parameters['resumption'] ?? null) ? $parameters['resumption'] : [];
        $token = $paused->resumptionToken();

        // nothing to add to a turn paused without resumption that stays off, nor to what the caller decides
        if (($token === null && ! self::hadResumptionOn($paused) && ! self::pausedWithoutToken($paused, $parameters['resumption'] ?? $this->fields['resumption'] ?? null))
            || isset($given['token']) || ($given['type'] ?? 'enabled') !== 'enabled') {
            return $parameters;
        }

        $resuming = [...$this->resumes[$paused->id]['parameters'] ?? [], ...$parameters];

        if (! array_key_exists('container', $parameters)) {
            $resuming['container'] = self::withContainerOf(self::overlay($this->fields, $resuming), $paused, latest: true)['container'] ?? null;
        }

        return [...$resuming, 'resumption' => $token === null ? ['type' => 'disabled'] : ['type' => 'enabled', 'token' => $token]];
    }

    /**
     * Whether a request that goes on with a reply would enable resumption with no token, for a `pause_turn` that came with it
     * off: the API takes such a turn with it off only.
     */
    private static function pausedWithoutToken(CreateResponse $paused, mixed $resumption): bool
    {
        return $paused->stop_reason === 'pause_turn' && $paused->resumptionToken() === null && $resumption !== null;
    }

    private function endTurn(): void
    {
        // a reply recorded, whole or in part, empties `$staged`, so this takes messages back only from a turn that left none
        if ($this->taken !== null && $this->staged !== []) {
            ['stored' => $this->stored, 'staged' => $this->staged] = $this->taken;
            $this->calls->putBack($this->taken['late']);
        } else {
            array_splice($this->staged, count($this->staged) - $this->givenToTurn);
            array_splice($this->staged, 0, $this->answeredByTurn);
        }

        $this->givenToTurn = $this->answeredByTurn = 0;
        $this->taken = null;

        $deferred = $this->deferred ?? [];
        $this->deferred = null;
        $this->stage($deferred);
    }

    /**
     * With nothing staged and the history ending in a turn whose stream ended early, or that was cut for good, stages that
     * turn's messages again, without the part of the reply that arrived. A paused turn it was going on with stays paused.
     */
    private function retryPartialTurn(): void
    {
        $tail = $this->stored[count($this->stored) - 1] ?? null;
        $retried = self::isOnlyRetried($tail);

        if ($this->staged !== [] || $tail === null || ($tail instanceof CreateResponse && ! $retried)) {
            return;
        }

        if ($retried) {
            array_pop($this->stored);
            // a call that ran in it can come back from the same pause with another input
            $this->ran = $this->stillRan();
            $this->calls->keepOnly($this->asSent());
            // the API can hold it
            $this->startNewThread();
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
     * stored ones and `$pending`, without what a refused model left that can't go back, each turn that ended unfinished as
     * the next message finds it. A system message nothing answered, as when its stream was cut off, goes after the user
     * messages that follow it, since the API refuses a user message right after one.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $pending
     * @param  bool  $resumes  whether the turn it ends in goes on: its replies then go on one message as they came, and the messages they answer as they went
     * @param  bool  $asCame  whether the request has the resumption beta, with which a reply that came with resumption on goes back as it came, its refused model's part too
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>|null  $stored  the stored messages, when others than the thread's
     * @return list<array<array-key, mixed>>
     */
    private function wholeHistory(array $pending, bool $resumes = false, bool $asCame = false, ?array $stored = null): array
    {
        $stored ??= $this->stored;
        $recorded = [...$stored, ...$pending];
        $turn = count($recorded);

        while ($resumes && $turn > 0 && (is_array($recorded[$turn - 1]) ? $recorded[$turn - 1]['role'] ?? null : 'assistant') === 'assistant') {
            $turn--;
        }

        $answered = min($turn, count($stored));

        while ($answered > 0 && self::replyOf($stored[$answered - 1]) === null) {
            $answered--;
        }

        $messages = [
            ...array_map(self::sentAgain(...), array_slice($recorded, 0, $answered)),
            ...array_map(self::messageParam(...), array_slice($recorded, $answered, $turn - $answered)),
        ];
        $ended = self::ended(array_slice($recorded, 0, $turn), $messages);
        $clean = self::withoutRefusedParts($ended);

        // with resumption on, every reply has its `stop_details`
        foreach ($asCame ? $ended : [] as $index => $message) {
            $clean[$index] = (self::replyOf($recorded[$index])->stop_details ?? null) === null ? $clean[$index] : $message;
        }

        // an unfinished reply goes whole when nothing of it is left, or only the note that a fallback model was about to take over
        $history = self::withSystemAfterUser(array_values(array_filter($clean, fn (array $message, int $index): bool => ! self::isUnfinished($recorded[$index])
            || self::blocks($messages[$index]) === []
            || array_filter(self::blocks($message), fn (mixed $block): bool => ! is_array($block) || ($block['type'] ?? null) !== 'fallback') !== [], ARRAY_FILTER_USE_BOTH)));

        return $turn === count($recorded) ? $history : [...$history, ...self::withLastTurnJoined(array_map(self::messageParam(...), array_slice($recorded, $turn)))];
    }

    /**
     * The messages with each turn that ended unfinished as the docs say to prepare it for the message after it, over every
     * part of the turn: without the server's calls that got no result, nor those of code execution, then without a
     * `connector_text` that no call or `fallback` block follows, and with the text it was cut in, which Claude sees only as
     * a block. A call of your own tools goes too where it can be a cut one, in a reply without resumption, whose
     * `connector_text` stays; with it, every call is whole, and answered (`answersToCutTurn()`), or a refused model's, which the API skips. A reply that came empty
     * stays so, as the API has it.
     *
     * @param  list<array<array-key, mixed>|CreateResponse|PartialReply>  $recorded
     * @param  list<array<array-key, mixed>>  $messages  the same ones, in a request's shape
     * @return list<array<array-key, mixed>>
     */
    private static function ended(array $recorded, array $messages): array
    {
        $results = self::answeredCalls($messages);

        for ($end = count($recorded) - 1; $end >= 0; $end = $start - 1) {
            $start = $end;

            if (self::replyOf($recorded[$end]) === null) {
                continue;
            }

            while ($start > 0 && self::replyOf($recorded[$start - 1]) !== null) {
                $start--;
            }

            if (! self::isUnfinished($recorded[$end])) {
                continue;
            }

            $whole = self::isWhole(array_slice($recorded, $start, $end - $start + 1));
            $followed = false;

            for ($index = $end; $index >= $start; $index--) {
                $kept = [];

                foreach (array_reverse(self::withoutUnanswered(self::blocks($messages[$index]), $results, $whole)) as $block) {
                    $type = is_array($block) ? $block['type'] ?? null : null;
                    $followed = $followed || $type === 'fallback' || in_array($type, self::CALLS, true);

                    if ($followed || ! $whole || $type !== 'connector_text') {
                        $kept[] = $block;
                    }
                }

                $messages[$index]['content'] = array_reverse($kept);
            }

            // an assistant message after it is the caller's own end of the turn
            $cut = ($messages[$end + 1]['role'] ?? null) === 'assistant' ? '' : self::cutText(self::replyOf($recorded[$end]));

            if ($cut !== '') {
                $messages[$end]['content'] = [...self::blocks($messages[$end]), ['type' => 'text', 'text' => $cut]];
            }
        }

        return $messages;
    }

    /**
     * The text a reply was cut in, '' when it was cut in none, or before any of it came.
     */
    private static function cutText(?CreateResponse $reply): string
    {
        foreach ($reply->incomplete_content ?? [] as $block) {
            if ($block->type === 'incomplete_text' && trim((string) $block->text) !== '') {
                return (string) $block->text;
            }
        }

        return '';
    }

    /**
     * Whether what a message finds of the last turn isn't what the API holds of it, so that the thread can't be continued.
     */
    private function endsOtherThanTheThread(): bool
    {
        if ($this->staged === [] || ! self::isUnfinished($this->stored[count($this->stored) - 1] ?? null)) {
            return false;
        }

        $turn = array_slice($this->stored, $this->lastTurnAt());
        $recorded = [...$turn, ...$this->staged];
        $messages = array_map(self::messageParam(...), $recorded);

        // after a turn that stopped early, a thread takes a user message, not more of the turn
        if (($messages[count($turn)]['role'] ?? null) === 'assistant') {
            return true;
        }

        return self::json(self::ended($recorded, $messages)) !== self::json($messages);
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
     * @param  bool  $keepsOwn  whether a call of your own tools stays all the same
     * @return list<mixed>
     */
    private static function withoutUnanswered(array $content, array $answered, bool $keepsOwn = false): array
    {
        return array_values(array_filter($content, fn (mixed $block): bool => ! is_array($block)
            || ! in_array($block['type'] ?? null, self::CALLS, true)
            || (is_string($block['id'] ?? null) && isset($answered[$block['id']]))
            || ($keepsOwn && ($block['type'] ?? null) === 'tool_use' && ! self::isFromCode($block))));
    }

    /**
     * Whether a reply was cut short on a tool call nobody will answer (out of tokens, or at a stop sequence, which can
     * keep a call whose input isn't whole): it's recorded as one whose stream ended early is. With resumption on, its calls
     * are whole.
     */
    private static function endsOnACutCall(CreateResponse $reply): bool
    {
        if (self::hadResumptionOn($reply) || ! in_array($reply->stop_reason, self::CUT, true)) {
            return false;
        }

        $message = self::messageParam($reply);
        $content = is_array($message['content'] ?? null) ? $message['content'] : [];

        return count(self::withoutUnanswered($content, self::answeredCalls([$message]))) < count($content);
    }

    /**
     * Sends the turn's request, again for as long as the thread recovers from the API's rejection. When the client resumes
     * turns by itself, the thread gives it each request that carries this one on.
     *
     * @template T
     *
     * @param  Closure(array<string, mixed>): T  $send
     * @return T
     */
    private function request(Closure $send, SentTurn $turn): mixed
    {
        $autoResume = self::autoResumeOf($this->messages);

        while (true) {
            $arguments = $this->arguments($turn);

            try {
                return $autoResume === null ? $send($arguments) : $autoResume->onThread(
                    fn (Turn $resumed, bool $threads): array => $this->goesOn($turn, $resumed, $threads),
                    fn (ErrorException $e): bool => $this->recoversFrom($e, $turn->fingerprint),
                    fn (): mixed => $send($arguments),
                );
            } catch (ErrorException $e) {
                // once a part of the turn is in, only the request that resumes it can go again
                if ($turn->resumedFrom !== null || ! $this->recoversFrom($e, $turn->fingerprint)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The fields that carry on a turn the client resumes by itself: on the thread, from the response it paused at, or with
     * the whole history when a fallback model wrote that, which a thread doesn't keep, or without the thread.
     *
     * @return array<string, mixed> null for one the request goes without
     */
    private function goesOn(SentTurn $turn, Turn $resumed, bool $threads): array
    {
        if ($threads && $turn->resumedFrom !== $resumed->id()) {
            $turn->resumed = $resumed;
            $turn->resumedFrom = $resumed->id();
            $this->anchorOn((string) $resumed->id(), $turn, ! $resumed->isFromAFallbackModel());
        }

        $fields = ['container', 'system', 'tools', 'messages', 'thread', 'resumption'];

        return [...array_fill_keys($fields, null), ...array_intersect_key($this->arguments($turn, $resumed, $threads), array_flip($fields))];
    }

    /**
     * The turn's next request, as `create()` takes it.
     *
     * @param  Turn|null  $resumed  the turn so far, when the client resumes it by itself
     * @return array<string, mixed>
     */
    private function arguments(SentTurn $turn, ?Turn $resumed = null, bool $threads = true): array
    {
        $arguments = self::overlay($turn->fields, $turn->parameters);

        if ($resumed !== null) {
            $id = $resumed->container()->id ?? null;
            $container = $arguments['container'] ?? null;
            $arguments = is_string($id) ? [...$arguments, 'container' => is_array($container) ? ['id' => $id] + $container : $id] : $arguments;
            $arguments['resumption'] = ['type' => 'enabled', 'token' => $resumed->token()];
        }

        $resumption = $arguments['resumption'] ?? null;
        $resumes = is_array($resumption) && isset($resumption['token']);
        // paused with resumption on, and no token to go on by, or none taken: the thread takes only that, so the turn goes in a
        // new one, as it came
        $sendsBack = ! $resumes && $turn->paused !== null && self::hadResumptionOn($turn->paused);
        $resumable = $resumption !== null || self::autoResumeOf($this->messages) !== null;
        unset($arguments['resumption']);

        // a thread keeps the set of betas it was created with, and what a message finds of the last turn can be other than
        // the API's
        if ($threads && $this->anchor !== null && (($resumable && ! isset($this->anchor['resumption'])) || $sendsBack || (! $resumes && $this->endsOtherThanTheThread()))) {
            $this->startNewThread();
        }

        $anchor = $threads ? $this->continuesFrom() : null;

        if ($threads) {
            $turn->createdWith = $this->createdWith($arguments);
        }

        if (isset($arguments['tools'])) {
            $arguments['tools'] = self::definitions($arguments['tools']);
        }

        $turn->resumable = $resumable || isset($anchor['resumption']);

        if ($threads) {
            $turn->fingerprint = $this->next === 'create_after_not_found' || isset($anchor['replayed_with']) ? self::fingerprint($arguments) : null;
            $turn->creates = $turn->creates || $anchor === null;
        }

        if ($anchor !== null) {
            unset($arguments['system'], $arguments['tools']);
            $arguments['messages'] = $resumed === null ? self::withSystemAfterUser(array_map(self::messageParam(...), $this->staged)) : [];
            $arguments['thread'] = ['type' => 'continue', 'previous_message_id' => $anchor['id']];
        } else {
            $arguments['messages'] = $this->wholeHistory($resumed === null ? $this->staged : [...$this->staged, ['role' => 'assistant', 'content' => $resumed->content()]], $resumes || $sendsBack, $turn->resumable);
        }

        // after the messages, since Vertex AI can miss the prompt cache when it comes before them
        if ($resumption !== null) {
            $arguments['resumption'] = $resumption;
        }

        if ($threads && $this->isThreading()) {
            $arguments['thread'] ??= ['type' => 'create'];
        }

        $betas = [...($this->isThreading() ? [self::BETA] : []), ...($turn->resumable ? [AutoResume::BETA] : [])];

        if ($betas !== []) {
            $arguments['betas'] = self::withBetas($arguments['betas'] ?? null, $betas);
        }

        $turn->betas = is_array($arguments['betas'] ?? null) ? array_values($arguments['betas']) : [];

        return $arguments;
    }

    /**
     * The next turn, or the request that resumes this one, continues from this response, or starts a new thread when the
     * API doesn't hold it.
     */
    private function anchorOn(string $id, SentTurn $turn, bool $holds): void
    {
        if (! $this->isThreading()) {
            return;
        }

        if (! $holds) {
            $this->startNewThread();

            return;
        }

        $this->anchor = [
            'id' => $id,
            'created_with' => $turn->createdWith['json'],
            'replayed_with' => $this->next === 'create_after_not_found' ? $turn->fingerprint : null,
            ...($turn->resumable ? ['resumption' => true] : []),
        ];
        $this->next = 'continue';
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
        // the thread's own betas are among those kept with a paused turn
        $betas = array_values(array_diff(array_filter(self::withBetas($fields['betas'] ?? null, []), is_string(...)), [self::BETA, AutoResume::BETA]));
        $fields = [...array_diff_key($fields, ['betas' => true]), ...($betas === [] ? [] : ['betas' => $betas])];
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
     * next turn starts a new thread. A refusal takes the paused turn it was to go on with along, which the docs say to
     * start again; a schema that was never matched leaves it to be resumed again.
     */
    private function recordReply(CreateResponse $reply, SentTurn $turn): void
    {
        $this->fields = self::withoutToken($this->fields);

        if (self::discards($reply)) {
            $this->discard($reply, $turn);

            return;
        }

        // a call cut off by the token limit gets no result, and the API refuses a history, or a thread, that waits for one
        $cut = self::endsOnACutCall($reply);
        $sent = $this->answeredByTurn + $this->givenToTurn;
        $given = $sent === count($this->staged) ? $sent : $this->givenToTurn;
        $this->stored = [...$this->stored, ...$this->staged, $cut ? new PartialReply($reply) : $reply];
        $this->staged = [];
        $this->calls->replied(RunningCalls::waitsOf(self::blocks(self::messageParam($reply)), [])['ids'] !== [] && self::answersWaits(self::overlay($turn->fields, $turn->parameters)['tools'] ?? null));
        unset($this->resumes[$reply->id]);

        if (self::isPausedAt($reply) && self::hadResumptionOn($reply)) {
            $this->resumes[$reply->id] = [
                'parameters' => array_diff_key([...self::keepable($turn->parameters), ...($turn->betas === [] ? [] : ['betas' => $turn->betas])], $this->updatedMeanwhile),
                // with the answers it made itself to a turn cut before it, unless something appended comes between
                'given' => $given,
            ];
        } elseif ($turn->paused === null || ! self::isUnfinished($reply)) {
            // the turn is over: the calls that ran before it was have their results in the history, or never will
            $this->ran = [];
        }

        if ($turn->creates && $this->isThreading()) {
            $this->fields = self::overlay($this->fields, array_diff_key($turn->createdWith['fields'], $this->updatedDuringTurn));
        }

        // a thread keeps one model, so the API doesn't keep a turn a fallback model wrote; one that ends on a cut call has to
        // be sent again without it. A resumed stream's message has the first response's ID, where the thread is at the last one's
        $this->anchorOn($turn->resumed?->id() ?? $reply->id, $turn, ! $cut && ! self::isFromAFallbackModel($reply));
        $this->fields = self::withContainerOf($this->fields, $reply);
    }

    private function discard(CreateResponse $reply, SentTurn $turn): void
    {
        $this->startNewThread();

        if ($reply->stop_reason === 'refusal' && $this->taken !== null) {
            $this->calls->refused($this->taken['late'], $this->taken['words'], array_map(self::messageParam(...), $this->stored));
            $this->taken['late'] = [];
        }

        if ($reply->stop_reason === 'refusal' && $turn->paused?->resumptionToken() !== null) {
            $this->endPausedTurn();
            $this->tookBack = true;
        }
    }

    /**
     * Fields without the resumption token given among them, which resumed the turn it was for and resumes no other.
     *
     * @internal for the tool runner and the Laravel package
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function withoutToken(array $fields): array
    {
        return is_array($fields['resumption'] ?? null) && isset($fields['resumption']['token']) ? [...$fields, 'resumption' => ['type' => 'enabled']] : $fields;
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
     * say: the output can be short of the schema, or its calls unsafe to run. Nor is a resumed turn's that only had again
     * what the paused reply holds, which stays to be resumed.
     */
    private function recordPartialReply(CreateResponse $snapshot, int $finished, bool $enforcesSchema, SentTurn $turn): void
    {
        if (self::discards($snapshot)) {
            $this->discard($snapshot, $turn);

            return;
        }

        $this->startNewThread();
        $content = $enforcesSchema ? [] : array_slice($snapshot->content, 0, $finished);
        $unfinished = $enforcesSchema ? null : $snapshot->content[$finished] ?? null;
        $text = $unfinished instanceof CreateResponseContent && $unfinished->type === 'text' ? $unfinished->text ?? '' : '';
        // the text of a block that ended as cut, with the reply not over yet
        $cut = $enforcesSchema ? '' : self::cutText($snapshot);

        if ($content === [] && max(strlen($text), strlen($cut)) <= strlen(self::cutText($turn->paused))) {
            $text = $cut = '';
        }

        if ($unfinished !== null && $text !== '') {
            $content[] = $unfinished;
        }

        $this->stored = [...$this->stored, ...$this->staged];
        $this->staged = [];
        $this->calls->replied(false);

        if ($content !== [] || $cut !== '') {
            $this->stored[] = new PartialReply(CreateResponse::from([...$snapshot->toArray(), 'content' => array_map(fn (CreateResponseContent $block): array => $block->toArray(), $content)], $snapshot->meta()));
        }
    }

    /**
     * Container-bound server tools reject a request that leaves out the container the one before it ran in, so its ID
     * goes on later turns unless the caller named one; a request that resumes the reply takes no other (`$latest`).
     *
     * @internal for the tool runner
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function withContainerOf(array $fields, CreateResponse $reply, bool $latest = false): array
    {
        $id = is_string($reply->container['id'] ?? null) ? $reply->container['id'] : null;
        $container = $fields['container'] ?? null;

        return match (true) {
            $id === null => $fields,
            $container === null, $latest && ! is_array($container) => [...$fields, 'container' => $id],
            // `+`, so a caller's `'id' => null` doesn't take the place of the reply's
            is_array($container) && ($latest || ! isset($container['id'])) => [...$fields, 'container' => ['id' => $id] + $container],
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
     * What resuming each paused reply takes, from the state.
     *
     * @return array<string, array{parameters: array<string, mixed>, given: int}>
     */
    private static function resumesOf(mixed $state): array
    {
        $resumes = [];

        foreach (is_array($state) ? $state : [] as $id => $resume) {
            $given = is_array($resume) ? $resume['given'] ?? 0 : 0;
            $parameters = is_array($resume) && is_array($resume['parameters'] ?? null) ? self::withStringKeys($resume['parameters']) : [];

            if (isset($parameters['tools'])) {
                $parameters['tools'] = self::definitions($parameters['tools']);
            }

            $resumes[(string) $id] = ['parameters' => self::keepable($parameters), 'given' => is_int($given) ? max(0, $given) : 0];
        }

        return $resumes;
    }

    /**
     * The results of the calls that ran before their turn was done, from the state.
     *
     * @return array<string, array{result: array<string, mixed>, pushed: list<array<array-key, mixed>>}>
     */
    private static function ranOf(mixed $state): array
    {
        $ran = [];

        foreach (is_array($state) ? $state : [] as $id => $call) {
            if (is_array($call) && is_array($call['result'] ?? null)) {
                $pushed = is_array($call['pushed'] ?? null) ? array_values(array_filter($call['pushed'], is_array(...))) : [];
                $ran[(string) $id] = ['result' => self::withStringKeys($call['result']), 'pushed' => array_map(self::messageParam(...), $pushed)];
            }
        }

        return $ran;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     */
    private static function withStringKeys(array $value): array
    {
        return array_combine(array_map(strval(...), array_keys($value)), $value);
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
     * @return array{id: string, created_with: array{system: string, tools: string}, replayed_with: string|null, resumption?: true}|null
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
            ? ['id' => $anchor['id'], 'created_with' => ['system' => $system, 'tools' => $tools], 'replayed_with' => $replayedWith, ...(($anchor['resumption'] ?? false) === true ? ['resumption' => true] : [])]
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
     * @param  list<string>  $needed
     * @return list<mixed>
     */
    private static function withBetas(mixed $betas, array $needed): array
    {
        $betas = match (true) {
            is_array($betas) => array_values($betas),
            is_string($betas) && $betas !== '' => [$betas],
            default => [],
        };

        return [...$betas, ...array_values(array_diff($needed, array_filter($betas, is_string(...))))];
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
