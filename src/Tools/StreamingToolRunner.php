<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Contracts\Resources\MessagesContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Threads\MessageThread;
use RuntimeException;
use WeakReference;

/**
 * The tool loop, yielding each turn's stream: read it as any stream (its events, `text()`, `finalMessage()`), and once
 * the loop body is done the runner reads the rest, runs the tools and sends the next turn. With `runToolsEagerly`, each
 * tool call starts while the reply still streams, as soon as Claude has moved on from it, unless `deferToolCall()`
 * holds it. A port of the official TypeScript runner's streaming mode (v1.3.0), which the PHP SDK doesn't have.
 *
 * @extends BaseToolRunner<StreamResponse<CreateStreamedResponse>>
 */
class StreamingToolRunner extends BaseToolRunner
{
    /**
     * The last tool call to stop streaming, until Claude moves on from it: a call's own stop isn't enough, since a reply
     * cut off by `max_tokens` stops its last call too.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $closed = null;

    /**
     * The calls Claude has moved on from, started once the caller is done with the event that showed it.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $ready = [];

    /**
     * The reply's tool calls that have stopped streaming, in Claude's order, since the last `fallback` block.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $streamed = [];

    /**
     * The calls `deferToolCall()` holds, by `tool_use` id.
     *
     * @var array<string, true>
     */
    private array $held = [];

    /**
     * Whether a refusal handed the reply to a fallback model, after which no call starts early.
     */
    private bool $fallback = false;

    /**
     * The type of each block of the reply, by index, from its start.
     *
     * @var array<int, ?string>
     */
    private array $types = [];

    /**
     * The calls of the turn's earlier parts that haven't started, when it goes on from a paused reply: they start before any
     * of this part's, once it shows that Claude moved on.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $before = [];

    /**
     * Whether the run has ended or the caller stopped it, after which no call starts early.
     */
    private bool $over = false;

    /**
     * The toolsets whose later calls in the reply wait for it, one of their calls having been held or having failed.
     *
     * @var array<string, true>
     */
    private array $waiting = [];

    /**
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages` as the start of the history
     * @param  list<ToolContract|array<array-key, mixed>>  $tools  tools the runner answers, and plain definitions it only sends
     * @param  MessageThread|bool  $thread  a thread of your own to run over, true for one of its own, false for none
     * @param  bool  $runToolsEagerly  start each tool call while the reply streams; a call that isn't safe to run for a
     *                                 reply that changes course is held with `deferToolCall()`
     */
    public function __construct(
        MessagesContract $client,
        array $parameters,
        array $tools = [],
        ?int $maxIterations = null,
        MessageThread|bool $thread = true,
        private readonly bool $runToolsEagerly = false,
    ) {
        parent::__construct($client, $parameters, $tools, $maxIterations, $thread);
    }

    /**
     * Holds a call of the current reply until the reply is done, when the loop (or `generateToolResponse()`) runs it,
     * where `runToolsEagerly` would start it while the reply streams. A call never starts before the stream's callbacks
     * and the loop over its events are done with the event that showed Claude moved on from it, so call this from
     * `onContentBlock()` or that loop once you see the call. It does nothing for a call that has run.
     *
     * @param  CreateResponseContent|array<array-key, mixed>|string  $toolUse  the call's `tool_use` block, or its id
     */
    public function deferToolCall(CreateResponseContent|array|string $toolUse): void
    {
        $id = match (true) {
            is_string($toolUse) => $toolUse,
            $toolUse instanceof CreateResponseContent => $toolUse->id,
            default => $toolUse['id'] ?? null,
        };

        if (is_string($id) && ! $this->hasRun($id)) {
            $this->held[$id] = true;
        }
    }

    /**
     * The calls of the current reply that `deferToolCall()` holds, in Claude's order, as their `tool_use` blocks: read
     * it once the stream is done. One a refused model made before a fallback took over isn't among them, since it never
     * runs, and none is when the reply is refused or never matched its schema. Empty without `runToolsEagerly`.
     *
     * @return list<array<array-key, mixed>>
     */
    public function deferredToolCalls(): array
    {
        return array_values(array_filter($this->streamed, fn (array $call): bool => is_string($call['id'] ?? null) && isset($this->held[$call['id']]) && ! $this->hasRun($call['id']) && ! $this->isWait($call)));
    }

    /**
     * @return StreamResponse<CreateStreamedResponse>
     */
    protected function sendTurn(): StreamResponse
    {
        $stream = parent::sendTurn();

        if ($this->runToolsEagerly) {
            // weak, as the runner holds the stream: a cycle would keep a stream dropped half read from ending (its usage
            // reported, its body closed, its thread's turn ended) until the cycle collector ran
            $runner = WeakReference::create($this);
            $self = WeakReference::create($stream);

            // the reference goes on too, never the stream: the trace of an exception from a tool's hook keeps the arguments
            $stream->onEvent(static fn (CreateStreamedResponse $event) => $runner->get()?->track($event, $self))
                // the last call is moved on from at `message_delta`, which the caller is done with once the stream ends
                ->onEnd(static fn (StreamResponse $ended) => $ended->completed() ? $runner->get()?->startReady() : null);
        }

        return $stream;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return StreamResponse<CreateStreamedResponse>
     */
    protected function request(array $parameters): StreamResponse
    {
        $this->resetTurn();

        return $this->client->createStreamed($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return StreamResponse<CreateStreamedResponse>
     */
    protected function threadTurn(MessageThread $thread, array $parameters): StreamResponse
    {
        $this->resetTurn();

        return $thread->sendStream(null, $parameters);
    }

    /**
     * @param  StreamResponse<CreateStreamedResponse>  $item
     */
    protected function reply(mixed $item): CreateResponse
    {
        foreach ($item as $event) {
            // read to its end
        }

        // an `error` event or a dropped connection the caller caught: going on would answer half a reply
        if (! $item->completed()) {
            throw new RuntimeException('The turn\'s stream ended before its reply did, so the run can\'t go on from it.');
        }

        return $item->finalMessage();
    }

    protected function stopped(): void
    {
        $this->over = true;
        $this->ready = [];
        $this->closed = null;
    }

    /**
     * Follows the reply as it streams, before the caller gets each event: a call is ready once Claude moves on from it
     * (the next block starts, or the reply stops with `tool_use`), and starts at the next event. The event is noted before
     * any call starts, so nothing of it is lost when a call's hook throws and the caller reads on.
     *
     * @param  WeakReference<StreamResponse<CreateStreamedResponse>>  $stream
     */
    private function track(CreateStreamedResponse $event, WeakReference $stream): void
    {
        // a refusal, or output that never matched its schema: none of the reply's calls run, those that waited either
        if ($event->type === 'message_delta' && in_array($event->delta->stop_reason, ['refusal', 'schema_enforcement_failed'], true)) {
            $this->ready = $this->streamed = $this->before = [];
            $this->closed = null;
        }

        // the caller is done with the event that showed Claude had moved on from these
        $moved = count($this->ready);
        $this->note($event, $stream);
        $this->startReady($moved);
    }

    /**
     * @param  WeakReference<StreamResponse<CreateStreamedResponse>>  $stream
     */
    private function note(CreateStreamedResponse $event, WeakReference $stream): void
    {
        if ($event->type === 'content_block_start' && $event->index !== null) {
            $this->types[$event->index] = $event->content_block_start->type;
        }

        // listed after a fallback too, so deferredToolCalls() shows a call the fallback model made
        $closed = $event->type === 'content_block_stop' && $event->index !== null && ($this->types[$event->index] ?? null) === 'tool_use'
            ? ($stream->get()?->currentMessage()?->content[$event->index] ?? null)?->toArray()
            : null;

        if ($closed !== null) {
            $this->streamed[] = self::call($closed);
        }

        if ($event->type === 'content_block_start' && $event->content_block_start->type === 'fallback') {
            // the calls before it are the refused model's, never answered, and the refusal can have cut the last short
            $this->fallback = true;
            $this->closed = null;
            $this->streamed = $this->before = [];
        }

        if ($this->fallback) {
            return;
        }

        if ($event->type === 'content_block_start' || ($event->type === 'message_delta' && $event->delta->stop_reason === 'tool_use')) {
            $this->ready = [...$this->ready, ...$this->before, ...($this->closed === null ? [] : [$this->closed])];
            $this->before = [];
            $this->closed = null;
        }

        if ($closed !== null) {
            $this->closed = $closed;
        }
    }

    /**
     * Each turn, a compaction's included, starts with nothing held or started early; one that goes on from a paused reply
     * with the calls of its earlier parts: those held stay held, and a toolset that failed one, or has one held, waits.
     */
    private function resetTurn(): void
    {
        $this->closed = null;
        $this->ready = $this->streamed = $this->types = $this->waiting = $this->before = $held = [];

        foreach ($this->runToolsEagerly ? $this->earlierCalls() : [] as ['call' => $call, 'failed' => $failed]) {
            $id = is_string($call['id'] ?? null) ? $call['id'] : '';
            $this->streamed[] = $call;

            if (isset($this->held[$id])) {
                $held[$id] = true;
            }

            if (($failed === true || isset($held[$id])) && is_string($call['toolset_name'] ?? null)) {
                $this->waiting[$call['toolset_name']] = true;
            }

            if ($failed === null) {
                $this->before[] = $call;
            }
        }

        $this->held = $held;
        $this->fallback = $this->fellBackEarlier();
    }

    /**
     * Starts the calls that are ready, the first `$count` of them.
     */
    private function startReady(?int $count = null): void
    {
        // a caller who took the turn over, or stopped the run, keeps the calls from running
        if ($this->over || $this->changedByCaller()) {
            $this->ready = [];

            return;
        }

        // taken off first: a call whose hook throws isn't started again here, and the loop has its result
        foreach (array_splice($this->ready, 0, $count) as $call) {
            // the next request answers it, once every call of the reply has started
            if ($this->isWait($call)) {
                continue;
            }

            $id = is_string($call['id'] ?? null) ? $call['id'] : '';
            $family = is_string($call['toolset_name'] ?? null) ? $call['toolset_name'] : null;

            // a toolset runs its calls in Claude's order and stops at its first failure, so once one of its calls is
            // held or fails, its later calls wait for the reply
            if (isset($this->held[$id]) || ($family !== null && isset($this->waiting[$family]))) {
                if ($family !== null) {
                    $this->waiting[$family] = true;
                }

                continue;
            }

            // held from before the call, so its later calls wait too when its hook throws
            if ($family !== null) {
                $this->waiting[$family] = true;
            }

            $result = $this->startCall($call);

            if ($family !== null && ($result['is_error'] ?? false) !== true) {
                unset($this->waiting[$family]);
            }
        }
    }
}
