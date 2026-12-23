<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Contracts\Resources\MessagesContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Threads\MessageThread;
use Anthropic\Threads\RunningCalls;
use Anthropic\Tools\Mcp\McpTool;
use ArrayObject;
use Closure;
use Generator;
use IteratorAggregate;
use LogicException;
use OpenTelemetry\API\Trace\TracerInterface;
use RuntimeException;
use Throwable;

/**
 * The agentic loop both tool runners share, a port of the official PHP SDK's `BetaToolRunner` (v1.3.0) onto this
 * client's types: it sends the request, yields each turn, runs the tools Claude calls and sends their results, until a
 * reply calls none. `ToolRunner` yields each reply; `StreamingToolRunner` yields each turn's stream.
 *
 * It runs over a message thread by default, so each request after the first sends only its new messages, and `system`
 * and `tools` stay as the first request had them (`addTools()` and `removeTools()` change what Claude may call without
 * touching `tools`); `thread: false` sends the whole history every time. A tool that throws answers its call with
 * `is_error: true` and the exception's message, as the official runners do, and `onToolCall()` sees every call.
 *
 * With a `WaitTool` among the tools, one that returns `ToolRunning` runs on while Claude does other work, and `finish()` gives
 * its outcome, which goes with the next request. The run ends when Claude only waits for it, or ends its turn, unless the
 * outcome is there or the wait tool's `until` holds the run.
 *
 * @template TItem of CreateResponse|StreamResponse<CreateStreamedResponse>
 *
 * @implements IteratorAggregate<int, TItem>
 */
abstract class BaseToolRunner implements IteratorAggregate
{
    /**
     * Run the turn's tool calls and send their results; with none, stop.
     */
    private const RUN_TOOLS = 'run_tools';

    /**
     * The turn is unfinished: send it back as it is, running nothing, so the server goes on with it.
     */
    private const RESUME = 'resume';

    /**
     * The turn is final: the loop ends on it, and its tool calls aren't run.
     */
    private const STOP = 'stop';

    private const MESSAGES_LOCKED = 'The messages can\'t change while the conversation is compacted, since the compaction response replaces them: make the change on the next turn.';

    private bool $consumed = false;

    /**
     * Whether the caller changed the history while handling the last reply, so the runner appends nothing for it.
     */
    private bool $mutated = false;

    /**
     * The `tools` as given: `ToolContract`s and plain definitions.
     *
     * @var list<ToolContract|array<array-key, mixed>>
     */
    private array $tools;

    /**
     * The tools the runner answers, by name, and the unnamed ones (a toolset's handler).
     *
     * @var array<string, ToolContract>
     */
    private array $runnable = [];

    /**
     * @var list<ToolContract>
     */
    private array $unnamed = [];

    /**
     * Without a thread, the request's fields but `messages` and `tools`, and the history.
     *
     * @var array<string, mixed>
     */
    private array $fields;

    /**
     * @var list<array<array-key, mixed>>
     */
    private array $messages;

    /**
     * The `tool_addition` and `tool_removal` blocks of the next `system` message, in the order they were asked for.
     *
     * @var list<array<string, mixed>>
     */
    private array $pendingToolChanges = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $pendingCompaction = null;

    /**
     * While the caller handles a compaction response.
     */
    private bool $compacting = false;

    /**
     * The runnable tools the history had removed when a compaction was asked for.
     *
     * @var array<string, ToolContract>
     */
    private array $removedByHistory = [];

    /**
     * When set, it holds the history and the fields, and the runner's own aren't sent.
     */
    private ?MessageThread $thread = null;

    /**
     * The caller's history without the reply, while the caller handles a reply the thread already recorded.
     *
     * @var list<array<array-key, mixed>|CreateResponse>|null
     */
    private ?array $messagesWithoutReply = null;

    /**
     * @var list<Closure(array<array-key, mixed>, array<string, mixed>, ?Throwable): void>
     */
    private array $onToolCall = [];

    /**
     * The results of the current reply's calls that have run, by `tool_use` id, so that no call runs twice: one a
     * streamed reply started early, or one `generateToolResponse()` ran, isn't run again by the loop.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $ran = [];

    /**
     * The message answering the current reply's calls, once made, until the caller changes the history.
     *
     * @var array{role: 'user', content: list<array<string, mixed>>}|null
     */
    private ?array $toolResponse = null;

    /**
     * The message the cached answer answers: one message's answer is never sent for another.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $answeredFor = null;

    /**
     * The current reply's calls when it didn't stop to have them run (cut short, or one to discard), by `tool_use` id, those
     * before a `fallback` block too: they never run, whoever puts a copy of it in the history, whole or changed.
     *
     * @var array<string, true>
     */
    private array $neverRun = [];

    /**
     * The id of the call whose tool, or onToolCall() callback, is running.
     */
    private ?string $calling = null;

    /**
     * What the current reply's calls pushed as they ran, by `tool_use` id: it goes after a call's result, or nowhere when
     * that isn't sent.
     *
     * @var array<string, list<array<array-key, mixed>>>
     */
    private array $pushedByCalls = [];

    /**
     * What a toolset set up or driven wrong threw, or a tool that runs on without the wait tool, which ends the run, even
     * when the caller catches it.
     */
    private ToolsetException|InvalidArgumentException|null $misuse = null;

    /**
     * Without a thread, what has come of the calls that run on.
     */
    private RunningCalls $calls;

    /**
     * Whether the run is over, after which `getParams()` gives the messages with every result that came.
     */
    private bool $over = false;

    /**
     * The last reply of your own thread, when the run had nothing to send after it: a call it waits for still runs.
     */
    private ?CreateResponse $waitsOn = null;

    /**
     * Whether a summary took your own thread off its thread, which going back to before the run undoes.
     */
    private bool $summarized = false;

    /**
     * What the calls pushed, their results in the history, that waits until something may follow the results.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $afterResults = [];

    /**
     * Your own thread as it was before the run, which a refused run is taken back to.
     */
    private ?MessageThread $unrun = null;

    /**
     * Whether the current turn is a compaction's response, which isn't a reply.
     */
    private bool $compacted = false;

    /**
     * The turn the caller is handling, or the last one.
     *
     * @var TItem|null
     */
    private mixed $current = null;

    /**
     * The blocks of the current turn's earlier parts, when the turn goes on from a paused reply: their calls are its calls.
     *
     * @var list<mixed>
     */
    private array $earlier = [];

    /**
     * Without a thread, the paused reply the next request goes on with.
     */
    private ?CreateResponse $goesOn = null;

    /**
     * Whether the first reply is the end of a turn your own thread held a resumption token for.
     */
    private bool $resumesFirst = false;

    /**
     * Whether that turn was refused, and the caller took the run on without it.
     */
    private bool $leftPaused = false;

    private ?ToolRunnerSpans $spans = null;

    /**
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages` as the start of the history
     * @param  list<ToolContract|array<array-key, mixed>>  $tools  tools the runner answers, and plain definitions it only sends
     * @param  MessageThread|bool  $thread  a thread of your own to run over, true for one of its own, false for none
     */
    public function __construct(
        protected readonly MessagesContract $client,
        array $parameters,
        array $tools = [],
        private ?int $maxIterations = null,
        MessageThread|bool $thread = true,
    ) {
        self::rejectCompaction($parameters);
        self::rejectThread($parameters);

        if (isset($parameters['tools'])) {
            throw new InvalidArgumentException('Give the tool runner its tools as its own argument, not in the parameters.');
        }

        $messages = $parameters['messages'] ?? [];
        unset($parameters['messages']);

        $this->calls = new RunningCalls;
        $this->messages = self::messageList($messages);
        $this->fields = $parameters;
        $this->tools = array_values($tools);
        self::rejectOtherWait($this->tools);
        $this->index($this->tools);

        if ($thread instanceof MessageThread) {
            self::rejectCompaction($thread->parameters());

            // the thread's own tools run when none are given; given ones become the thread's, which a thread that
            // continues with others refuses at its next turn
            if ($this->tools === []) {
                $own = $thread->parameters()['tools'] ?? [];
                $this->tools = self::toolList(is_array($own) ? $own : []);
                $this->index($this->tools);
            }

            $this->thread = $thread;
            $this->unrun = $thread->fork();
            $this->thread->append(...$this->messages);
            $this->thread->update([...$this->fields, ...($tools === [] ? [] : ['tools' => $this->tools])]);
        } elseif ($thread) {
            $this->thread = new MessageThread($client, [...$this->fields, 'messages' => $this->messages, 'tools' => $this->tools === [] ? null : $this->tools], continueUnthreaded: true);
        }
    }

    /**
     * Each turn of the loop, a compaction included.
     *
     * @return Generator<int, TItem>
     */
    public function getIterator(): Generator
    {
        if ($this->consumed) {
            throw new RuntimeException('A tool runner runs once: this one has already run.');
        }

        $this->consumed = true;

        return $this->spans === null ? $this->loop() : $this->spans->run($this->loop(), $this->getParams());
    }

    /**
     * @return Generator<int, TItem>
     */
    private function loop(): Generator
    {
        try {
            yield from $this->turns();
        } finally {
            $this->over = true;
            $this->callStarted(null);
            $this->stopped();

            // the run ended, or the caller left it: a stream it left half read no longer keeps its thread's turn open
            if ($this->current instanceof StreamResponse) {
                try {
                    $this->current->close();
                } catch (Throwable) {
                    // an exception from the stream's own callbacks is dropped, as for a stream that is dropped
                }
            }

            $this->takeBackRefusedRun();

            // the calls a streamed reply started before it stopped early have run: the run that goes on with the turn gets
            // their results, and so does a message that ends it
            if (! $this->changedByCaller()) {
                $this->thread?->keepRan($this->ran, $this->pushedByCalls);
            }

            // what the calls pushed and no request took yet goes on the history, for your own thread's next turn, unless it
            // ends where only results can follow, or the caller left while handling a turn it had taken over
            if ($this->messagesWithoutReply === null || ! $this->changedByCaller()) {
                $this->messagesWithoutReply = null;

                $history = $this->history();

                // nor when it ends in calls nobody answered yet, which take nothing but their results
                if ($this->afterResults !== [] && ! $this->takesResultsAlone() && $this->withoutWaits(self::callsOf(self::lastTurn($history))) === []) {
                    $this->add($this->afterResults);
                }
            }
        }
    }

    /**
     * Takes a run that ended refused off your own thread: what Claude refused would be refused again with every later turn
     * that sends it. The runner's own thread, and the messages without one, end with it.
     */
    private function takeBackRefusedRun(): void
    {
        $reply = $this->current instanceof StreamResponse ? $this->current->currentMessage() : $this->current;

        if ($this->thread === null || $this->unrun === null || $this->compacted || $this->changedByCaller() || $reply?->stop_reason !== 'refusal') {
            return;
        }

        // the turn the run went on with is the one refused, which the docs say to start again
        if ($this->resumesFirst || $this->leftPaused) {
            $this->unrun->takeBackPausedTurn();
        }

        $this->thread->rewindTo($this->unrun, $this->summarized, refused: true);
        $this->unrun = null;
        $this->afterResults = $this->pendingToolChanges = [];
    }

    /**
     * @return Generator<int, TItem>
     */
    private function turns(): Generator
    {
        $iterations = 0;
        // a thread of your own can hold a paused turn: it's resumed before anything is added
        $this->thread?->dropCutReply();
        $paused = $this->thread?->isPaused() ?? false;
        $final = null;

        foreach ($paused && $this->thread !== null ? $this->thread->ran() : [] as $id => $call) {
            $this->ran[$id] = $call['result'];
            $this->pushedByCalls[$id] = $call['pushed'];
        }

        $resumes = $paused && $this->thread?->lastMessage()?->resumptionToken() !== null;

        // a thread of your own can end where Claude waits for a call that still runs, with nothing to tell it yet
        if (! $paused && $this->waitsStill()) {
            $goesOn = false;

            try {
                $goesOn = $this->goesOnPast(self::lastTurn($this->history()) ?? [], $iterations);
            } finally {
                if (! $goesOn) {
                    $this->takeBackFields();
                }
            }

            if (! $goesOn) {
                $this->waitsOn = $this->thread?->lastMessage();

                return;
            }
        }

        while ($this->maxIterations === null || $iterations < $this->maxIterations) {
            // before compacting, so a compaction due now summarizes them too
            $this->sendWhatWaits($paused);

            // the API compacts no conversation in which a call ran on
            if ($this->pendingCompaction !== null && RunningCalls::everIn($this->messagesOf($this->history()))) {
                $this->pendingCompaction = null;
            }

            // the API can't compact a conversation that ends mid-turn, so a paused turn is resumed first, and one that waits on
            // its results alone answered
            if ($this->pendingCompaction !== null && ! $paused && ! $this->takesResultsAlone()) {
                // a foreach, not `yield from`, so the keys go on counting (`iterator_to_array()` keeps every reply)
                foreach ($this->compact($this->pendingCompaction) as $compacted) {
                    yield $compacted;
                }

                continue;
            }

            // the caller holds the thread, and can have set `compaction` on it since
            self::rejectCompaction($this->thread?->parameters() ?? []);

            $this->mutated = $this->compacted = false;
            $iterations++;
            // the turn the run found paused, through each further pause
            $this->resumesFirst = $resumes = $resumes && $paused;

            $this->bringResults($paused);
            $answers = $this->thread?->answersByItself() === true;
            $this->messagesWithoutReply = $this->thread?->messages();
            // a history that is sent ends in no assistant message but the parts of a turn to go on with
            $this->earlier = $answers ? [] : self::blocksOf([self::lastTurn($this->history()) ?? []]);
            $this->neverRun = [];
            // the results of the calls before are in the history
            $this->callStarted(null);

            // what ran in the earlier parts of a turn stays done, and nothing of a part a caller went back before: its calls can
            // come back with other inputs
            $held = $paused ? array_fill_keys(array_map(self::idOf(...), self::toolCalls($this->earlier)), true) : [];
            $this->ran = array_intersect_key($this->ran, $held);
            $this->pushedByCalls = array_intersect_key($this->pushedByCalls, $held);

            // the parts of a turn a token resumes, which a refusal ends for good
            $asked = $this->history();
            $byToken = ($paused && ($this->thread?->lastMessage() ?? $this->goesOn)?->resumptionToken() !== null) || MessageThread::withoutToken($this->fields) !== $this->fields;
            $resumed = $byToken ? self::partsAt($asked, count($asked)) : 0;

            $this->forgetAnswer();
            // no turn while its request is out: one that fails leaves none
            $this->current = null;
            $item = $this->current = $this->sendTurn();
            // with what the turn brought of the calls that run on
            $this->messagesWithoutReply = $answers ? $this->thread?->messagesBefore($item) : $this->messagesWithoutReply;
            $before = $this->goesOn;
            $this->goesOn = null;

            // a token of the caller's resumed this turn, and no other
            $this->fields = MessageThread::withoutToken($this->fields);

            // before the caller sees the reply, as the thread does, so a caller's change to `container` stands; a
            // container-bound tool refuses a request without it
            if ($this->thread === null && $item instanceof CreateResponse) {
                $this->fields = MessageThread::withContainerOf($this->fields, $item);
            }

            $container = $this->fields['container'] ?? null;

            yield $item;

            // read to its end first: a streamed turn ends on the thread when its stream does, so the history waits for it
            $message = $this->reply($item);
            $this->stopOnMisuse();

            // a streamed reply's container is known only now, and goes on unless the caller set one while handling it
            if ($this->thread === null && ! $item instanceof CreateResponse && ($this->fields['container'] ?? null) === $container) {
                $this->fields = MessageThread::withContainerOf($this->fields, $message);
            }

            $callerMessages = $this->history();
            $this->messagesWithoutReply = null;
            $this->calls->replied($this->thread === null && RunningCalls::waitsOf($message->toArray()['content'], [])['ids'] !== [] && $this->answersWaits());

            // the docs start such a turn again: a caller who keeps the history going on has it without the refused one
            if ($resumed > 0 && $message->stop_reason === 'refusal' && json_encode(array_slice($callerMessages, 0, count($asked))) === json_encode($asked)) {
                array_splice($callerMessages, count($asked) - $resumed, $resumed);
                $this->messages = $this->thread === null ? self::messageList($callerMessages) : $this->messages;
                $this->leftPaused = $this->leftPaused || $this->resumesFirst;
                $before = null;
            }

            $next = $this->nextStepFrom($message);
            $paused = $next === self::RESUME;

            foreach ($next === self::RUN_TOOLS ? [] : $message->content as $block) {
                if ($block->type === 'tool_use' && $block->id !== null) {
                    $this->neverRun[$block->id] = true;
                }
            }

            // the thread holds the reply already, so the run goes on while there's something to send
            if ($this->thread !== null && ! $this->changedByCaller()) {
                if (($next === self::RUN_TOOLS && $this->answerOnThread($this->thread)) || $paused || $this->goesOnAfter($message, $iterations)) {
                    continue;
                }

                $final = $message;

                break;
            }

            // a caller that changed the history while handling the reply is keeping it: nothing is appended for it
            if (! $this->changedByCaller()) {
                // a reply the API says to discard stays out of the history, as a thread keeps it out
                if (! MessageThread::discards($message)) {
                    $this->messages[] = MessageThread::messageParameter($message);
                }

                if ($next === self::STOP) {
                    if ($this->goesOnAfter($message, $iterations)) {
                        continue;
                    }

                    $final = $message;

                    break;
                }

                if ($paused) {
                    $this->goesOn = $message;

                    continue;
                }
            }

            // checked first: a history that drops the reply starts a new thread, which would take another `system` or `tools`
            $this->thread?->assertNextTurnCanBeSent();
            $this->thread?->setMessages($callerMessages);

            $history = $this->history();

            // a caller who changed a field, or took back what came, can leave the history at a paused reply still
            if ($this->thread === null) {
                foreach ($this->changedByCaller() ? [$before, $message] : [] as $reply) {
                    if ($reply !== null && $history !== [] && self::isPausedAt($reply) && MessageThread::sameMessage($reply, $history[count($history) - 1])) {
                        $this->goesOn = $reply;

                        break;
                    }
                }
            }

            $paused = $this->thread?->isPaused() ?? $this->goesOn !== null;
            $answer = $paused ? null : $this->answer(self::lastTurn($history));

            if ($answer !== null) {
                $this->addResults($answer);
            } elseif (! $this->changedByCaller()) {
                if ($this->goesOnAfter($message, $iterations)) {
                    continue;
                }

                $final = $message;

                break;
            } else {
                $this->resultsAreIn(self::blocksOf(array_slice($history, self::afterTheLastReply($history))));
            }
        }

        if ($final !== null) {
            $this->takeBackRefusedRun();
        }

        $compaction = $final === null ? null : $this->pendingCompactionAfter($final);

        if ($compaction !== null) {
            foreach ($this->compact($compaction) as $compacted) {
                yield $compacted;
            }
        }
    }

    /**
     * Whether the run goes on after a reply that leaves it no tool to run.
     */
    private function goesOnAfter(CreateResponse $reply, int $iterations): bool
    {
        return in_array($reply->stop_reason, ['tool_use', 'end_turn'], true) && $this->goesOnPast(self::lastTurn($this->history()) ?? [], $iterations);
    }

    /**
     * Whether the run goes on past a turn that only waits for a call that runs on, or that ended while one does: an outcome is
     * there to send, or the wait tool's `until` brings something. An update alone doesn't carry the run on, since each costs a
     * request. A wait that nothing holds is answered at once.
     *
     * @param  array<array-key, mixed>  $turn
     */
    private function goesOnPast(array $turn, int $iterations): bool
    {
        $content = is_array($turn['content'] ?? null) ? $turn['content'] : [];
        $waits = RunningCalls::waitsOf($content, []);

        if (! $this->answersWaits() || ! $waits['alone']) {
            return false;
        }

        // only results can follow a server tool's call, so the turn isn't over
        if ($waits['ids'] !== [] && MessageThread::waitsForServer($content)) {
            return true;
        }

        $runs = $this->runningCalls() !== [];
        // Claude went on from what the run had sent, so a refusal from here on is taken back to here
        $reached = $this->unrun === null ? null : $this->thread?->fork();
        $goesOn = ($waits['ids'] !== [] && ! $runs) || $this->hasResults(outcomes: true) || ($runs && ($this->maxIterations === null || $iterations < $this->maxIterations) && $this->hold($content));

        if ($goesOn && $reached !== null) {
            $this->unrun = $reached;
            $this->resumesFirst = $this->leftPaused = $this->summarized = false;
        }

        return $goesOn;
    }

    /**
     * Holds the run on the wait tool's `until`, for as long as Claude and the tool allow, and says whether it goes on: with what
     * came, or because the wait is over.
     *
     * @param  array<array-key, mixed>  $content  the turn's
     */
    private function hold(array $content): bool
    {
        $wait = array_values(array_filter($this->tools, fn (ToolContract|array $tool): bool => $tool instanceof WaitTool))[0] ?? null;

        if (! $wait instanceof WaitTool || $wait->until === null) {
            return false;
        }

        $limits = $wait->maxSeconds === null ? [] : [$wait->maxSeconds];
        $waits = false;

        foreach ($content as $block) {
            if (is_array($block) && RunningCalls::isWait($block)) {
                $waits = true;
                $input = $block['input'] ?? null;
                $timeout = $input instanceof ArrayObject || is_array($input) ? $input['timeout_seconds'] ?? null : null;
                $limits = is_int($timeout) || is_float($timeout) ? [...$limits, max(0, (int) $timeout)] : $limits;
            }
        }

        $limit = $limits === [] ? null : min($limits);
        $before = json_encode($this->history());
        $start = hrtime(true);

        ($wait->until)($this, $limit);

        // a message it pushed takes nothing over: the turn is done
        $this->mutated = false;

        return $this->hasResults() || json_encode($this->history()) !== $before
            // a sleep can end a moment early
            || ($waits && $limit !== null && (hrtime(true) - $start) / 1e9 >= $limit - 0.1);
    }

    /**
     * After a run that sent nothing, your own thread keeps the `system` and `tools` it was created with, or its next turn would
     * be refused for the run's. The same tools stay the run's, whose handlers a restored thread doesn't have.
     */
    private function takeBackFields(): void
    {
        $before = $this->unrun?->parameters() ?? [];
        $had = array_map(fn (mixed $tool): mixed => $tool instanceof ToolContract ? $tool->toArray() : $tool, is_array($before['tools'] ?? null) ? $before['tools'] : []);

        $this->thread?->update([
            ...(array_key_exists('system', $this->fields) ? ['system' => $before['system'] ?? null] : []),
            ...(json_encode($had) === json_encode($this->definitions()) ? [] : ['tools' => $before['tools'] ?? null]),
        ]);
    }

    /**
     * Whether your own thread ends where Claude waits for a call that still runs, or ended its turn meanwhile, with nothing to
     * send.
     */
    private function waitsStill(): bool
    {
        $turn = $this->unrun === null ? null : self::lastTurn($this->history());

        return is_array($turn['content'] ?? null) && ! MessageThread::waitsForServer($turn['content']) && $this->withoutWaits(self::callsOf($turn)) === [] && $this->runningCalls() !== [] && ! $this->hasResults();
    }

    /**
     * The calls that run on after their first result, as their `tool_use` blocks, as `MessageThread::runningCalls()` gives them.
     *
     * @return list<array<array-key, mixed>>
     */
    public function runningCalls(): array
    {
        return $this->thread?->runningCalls() ?? array_values($this->calls->running($this->messages));
    }

    /**
     * Ends a call that runs on with its outcome, which goes with the next request: what a tool returns, or a `ToolError` for one
     * that failed. Call it from the loop, from another tool, or from the wait tool's `until`; after the run, give it to the
     * thread. False, and nothing kept, for a call that has ended or that the run doesn't know.
     */
    public function finish(string $toolUseId, mixed $result = null): bool
    {
        return $this->thread?->finish($toolUseId, $result) ?? $this->calls->add($toolUseId, $result, true, $this->messages);
    }

    /**
     * Tells Claude how far a call that runs on has come, with the next request: what the updates before didn't say.
     */
    public function progress(string $toolUseId, mixed $output): bool
    {
        return $this->thread?->progress($toolUseId, $output) ?? $this->calls->add($toolUseId, $output, false, $this->messages);
    }

    /**
     * Whether something came of the calls that run on that the next request would tell: anything, or an outcome.
     */
    private function hasResults(bool $outcomes = false): bool
    {
        if ($this->thread !== null) {
            return $this->thread->hasResults($outcomes);
        }

        $sent = MessageThread::withResults($this->messages, $this->definitions(), clone $this->calls)['sent'] ?? [];

        return $outcomes ? RunningCalls::haveOutcome($sent) : $sent !== [];
    }

    /**
     * Without a thread, puts what came of the calls that run on, and the answers to Claude's waits, in the messages of the next
     * request, as a thread does.
     */
    private function bringResults(bool $paused): void
    {
        $brought = $this->thread !== null || $paused ? null : MessageThread::withResults($this->messages, $this->definitions(), $this->calls);

        if ($brought !== null) {
            $this->messages = $brought['messages'];
            $this->calls->take($brought['sent']);
        }
    }

    private function callStarted(?string $toolUseId): void
    {
        $this->thread?->callStarted($toolUseId);
        $toolUseId === null ? $this->calls->forgetStarted() : $this->calls->started($toolUseId);
    }

    /**
     * Whether Claude's calls of the wait tool are answered with the next request: a `WaitTool`, or its plain definition, is among
     * the tools. A handler of your own for it runs as any tool.
     */
    private function answersWaits(): bool
    {
        return array_filter($this->tools, fn (ToolContract|array $tool): bool => $tool instanceof WaitTool || (is_array($tool) && RunningCalls::canWait([$tool]))) !== [];
    }

    /**
     * Whether a call is one of Claude's waits, which nothing runs.
     *
     * @param  array<array-key, mixed>  $call
     */
    protected function isWait(array $call): bool
    {
        return RunningCalls::isWait($call) && $this->answersWaits();
    }

    /**
     * @param  list<array<array-key, mixed>>  $calls
     * @return list<array<array-key, mixed>>
     */
    private function withoutWaits(array $calls): array
    {
        return array_values(array_filter($calls, fn (array $call): bool => ! $this->isWait($call)));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function definitions(): array
    {
        return array_map(fn (ToolContract|array $tool): array => $tool instanceof ToolContract ? $tool->toArray() : $tool, $this->tools);
    }

    /**
     * Runs the whole loop and returns its last reply: your own thread's, when a call it waits for still runs and there was
     * nothing to send.
     */
    public function runUntilDone(): CreateResponse
    {
        $last = null;

        foreach ($this as $item) {
            $last = $item;
        }

        if ($last === null) {
            return $this->waitsOn ?? throw new RuntimeException('The tool runner ended without a reply.');
        }

        return $this->reply($last);
    }

    /**
     * The user message of `tool_result` blocks answering the current reply's tool calls, which the loop then sends as
     * it is: each call runs once, here or in the loop, and one a streamed reply started early isn't run again. Null
     * when the reply calls no tool, or didn't stop to have its calls run: only a `tool_use` stop does, where a call of a
     * reply cut off at `max_tokens` can be incomplete, and a refusal's never runs, nor does one Claude makes in place of a
     * compaction's summary. A `wait` call isn't among them: the next request answers it. A streamed turn is read to its end first. To send the results yourself while handling a reply, once this isn't null: `pushMessages($reply, $results)`.
     *
     * @return array{role: 'user', content: list<array<string, mixed>>}|null
     */
    public function generateToolResponse(): ?array
    {
        if ($this->current !== null) {
            $reply = $this->reply($this->current);

            return $this->compacted || self::nextStep($reply->stop_reason) !== self::RUN_TOOLS
                ? null
                : $this->answer(self::joined($this->earlier, $reply));
        }

        return $this->answer(self::lastTurn($this->history()));
    }

    /**
     * Records the run as an `anthropic.messages.tool_runner` span, and each tool call as an `anthropic.custom_tool_use`
     * span under it, with the official SDKs' attribute names and never a tool's input or result: through this tracer,
     * or the registered tracer provider's when the run starts. Needs `open-telemetry/api`. The run's requests get
     * their own spans from `OpenTelemetryMiddleware`, which nest under the run's.
     *
     * @return $this
     */
    public function withTracing(?TracerInterface $tracer = null, ?string $conversationId = null): static
    {
        $this->spans = new ToolRunnerSpans($tracer, $conversationId);

        return $this;
    }

    /**
     * Calls the callback with each tool call (its `tool_use` block), the `tool_result` it got, and the exception a tool
     * threw (a `ToolError` isn't one: it's the answer), before the result is sent.
     *
     * @param  Closure(array<array-key, mixed>, array<string, mixed>, ?Throwable): void  $callback
     * @return $this
     */
    public function onToolCall(Closure $callback): static
    {
        $this->onToolCall[] = $callback;

        return $this;
    }

    /**
     * Changes the parameters of later requests: the keys given replace the current ones (null removes a field, or the
     * tools), from an array or from a closure that gets them (as `getParams()` gives them); `max_iterations` among them
     * too. A new `tools` list also resets which tools the runner
     * answers to it, dropping what `addTools()` and `removeTools()` changed. Called while a reply is handled, it marks
     * the history as the caller's, so the runner appends nothing for that turn; from a tool as it runs, only with other
     * `messages`, and then its turn's results go only if those still hold the calls they answer. On a thread, `system` and `tools` can't
     * change during a run: run with `thread: false` for that.
     *
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $parameters
     */
    public function setMessagesParams(array|Closure $parameters): void
    {
        $new = is_array($parameters) ? $parameters : $parameters($this->getParams());

        self::rejectCompaction($new);
        self::rejectThread($new);

        $messages = is_array($new['messages'] ?? null) ? self::messageList($new['messages']) : null;

        // by value: a reply's empty tool input is a new `ArrayObject` each time the history is read
        if (($this->compacting || $this->calling !== null) && $messages !== null) {
            $same = json_encode($messages) === json_encode(self::messageList($this->history()));

            if ($this->compacting && ! $same) {
                throw new LogicException(self::MESSAGES_LOCKED);
            }

            // a closure hands them back as they were: a tool that changes a field as it runs leaves the turn to the runner
            $messages = $this->calling !== null && $same ? null : $messages;
        }

        if ($this->pendingCompaction !== null || $this->compacting) {
            self::assertNoCompactionEdit($new['context_management'] ?? null);
        }

        if (array_key_exists('max_iterations', $new)) {
            $this->maxIterations = is_int($new['max_iterations']) ? $new['max_iterations'] : null;
        }

        // null removes them; a closure hands `tools` back as they were, and rebuilding the map then would undo
        // addTools() and removeTools()
        $tools = array_key_exists('tools', $new) ? $new['tools'] ?? [] : null;

        if (is_array($tools) && $tools !== $this->tools) {
            self::rejectOtherWait(self::toolList($tools));
            $this->tools = self::toolList($tools);
            $this->runnable = $this->unnamed = $this->pendingToolChanges = $this->removedByHistory = [];
            $this->index($this->tools);
        }

        $fields = array_diff_key($new, ['messages' => true, 'tools' => true, 'max_iterations' => true]);
        $this->thread?->update(array_key_exists('tools', $new) ? [...$fields, 'tools' => $new['tools']] : $fields);
        $this->fields = array_filter([...$this->fields, ...$fields], fn (mixed $value): bool => $value !== null);

        if ($messages !== null) {
            if ($this->messagesWithoutReply === null) {
                $this->thread?->setMessages($messages);
            } else {
                $this->messagesWithoutReply = $messages;
            }

            if ($this->thread === null) {
                $this->calls->goOnFrom($messages, $this->messages);
            }

            $this->messages = $messages;
        }

        if ($this->calling === null || $messages !== null) {
            $this->forgetAnswer();
            $this->mutated = true;
        }
    }

    /**
     * Appends messages to the history. Called while a reply is handled, it marks the history as the caller's, as
     * `setMessagesParams()` does. Called from a tool or an `onToolCall()` callback as a call runs, it takes nothing over:
     * the messages go right after the turn's results, or once something may follow them (code execution, or a server tool
     * still running, waits for results alone). They stay in the history when the run ends before that, and are dropped with
     * results that are never sent, or when `max_iterations` ends the run where only results can follow.
     *
     * @param  array<array-key, mixed>|CreateResponse  ...$messages
     */
    public function pushMessages(array|CreateResponse ...$messages): void
    {
        if ($this->compacting) {
            throw new LogicException(self::MESSAGES_LOCKED);
        }

        // a list among the arguments is its messages, as the thread's append() takes it
        $flat = [];

        foreach ($messages as $message) {
            foreach (is_array($message) && array_is_list($message) ? $message : [$message] as $one) {
                if (is_array($one) || $one instanceof CreateResponse) {
                    $flat[] = $one;
                }
            }
        }

        // nothing to push takes nothing over: an empty list would otherwise drop the reply and its results
        if ($flat === []) {
            return;
        }

        if ($this->calling !== null) {
            $this->pushedByCalls[$this->calling] = [...$this->pushedByCalls[$this->calling] ?? [], ...self::messageList($flat)];

            return;
        }

        if ($this->messagesWithoutReply === null) {
            $this->thread?->append(...$flat);
        } else {
            array_push($this->messagesWithoutReply, ...$flat);
        }

        array_push($this->messages, ...self::messageList($flat));
        $this->forgetAnswer();
        $this->mutated = true;
    }

    /**
     * Gives Claude more tools without changing `tools`, which would miss the prompt cache: a tool the runner answers
     * runs at once, even for a call in the reply being handled, and its definition goes with the next request in a
     * `system` message. A plain definition is sent as given and never run, and takes the place of a runnable tool of
     * the same name. Pass the `inline-tools-2026-09-15` beta in `betas`; the runner doesn't add it. A computer or
     * browser toolset can't be added (a message can't define one, the docs say): it throws a `ToolsetException`, and
     * nothing of the call is added.
     *
     * @param  ToolContract|array<array-key, mixed>  ...$tools
     */
    public function addTools(ToolContract|array ...$tools): void
    {
        $definitions = array_map(fn (ToolContract|array $tool): array => $tool instanceof ToolContract ? $tool->toArray() : $tool, $tools);

        foreach ($definitions as $definition) {
            if (RunningCalls::canWait([$definition]) || (($definition['name'] ?? null) === 'wait' && $this->answersWaits())) {
                throw new InvalidArgumentException('addTools() can\'t add the wait tool, which the API takes in `tools` alone, nor another tool named wait beside it.');
            }

            $family = self::toolsetFamily($definition);

            if ($family !== null) {
                throw new ToolsetException("addTools() can't add the '".self::quotedName($family)."' toolset: a tool runner's toolsets come only from its tools param; change them with setMessagesParams(), or build a new runner");
            }
        }

        foreach ($tools as $index => $tool) {
            $definition = $definitions[$index];
            $name = is_string($definition['name'] ?? null) ? $definition['name'] : null;

            if ($name !== null && $tool instanceof ToolContract) {
                $this->runnable[$name] = $tool;
                // added while a compaction response is handled, it's no longer one the summarized history took away
                unset($this->removedByHistory[$name]);
            } elseif ($name !== null) {
                unset($this->runnable[$name]);
            } elseif ($tool instanceof ToolContract && ! in_array($tool, $this->unnamed, true)) {
                // a nameless handler that isn't a toolset's: answered by handles(), never by name
                $this->unnamed[] = $tool;
            }

            $this->pendingToolChanges[] = ['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => $definition]];
        }
    }

    /**
     * Takes tools away from Claude without changing `tools`: they stop being run at once, even for a call in the reply
     * being handled, and `addTools()` brings one back. Pass the `inline-tools-2026-09-15` beta in `betas`. A toolset, or a
     * name a toolset of the runner's goes by (`computer`), can't be removed: it throws a `ToolsetException`, and nothing
     * of the call is removed. A nameless handler that isn't a toolset's only stops being run, since no `tool_removal`
     * can name it.
     *
     * @param  ToolContract|string  ...$tools  the tools, or their names
     */
    public function removeTools(ToolContract|string ...$tools): void
    {
        $families = [];

        foreach ([...$this->tools, ...$this->unnamed] as $tool) {
            $family = self::toolsetFamily($tool instanceof ToolContract ? $tool->toArray() : $tool);

            if ($family !== null) {
                $families[$family] = true;
            }
        }

        foreach ($tools as $tool) {
            if (($tool instanceof ToolContract ? $tool->toArray()['name'] ?? null : $tool) === 'wait' && $this->answersWaits()) {
                throw new InvalidArgumentException('removeTools() can\'t remove the wait tool: the API needs it for as long as the conversation has a call that ran on.');
            }

            $family = $tool instanceof ToolContract ? self::toolsetFamily($tool->toArray()) : (isset($families[$tool]) ? $tool : null);

            if ($family !== null) {
                throw new ToolsetException("removeTools() can't remove the '".self::quotedName($family)."' toolset: a tool runner's toolsets come only from its tools param; remove it there with setMessagesParams(), or build a new runner without it");
            }
        }

        foreach ($tools as $tool) {
            $name = $tool instanceof ToolContract ? $tool->toArray()['name'] ?? null : $tool;

            if (! is_string($name)) {
                $this->unnamed = array_values(array_filter($this->unnamed, fn (ToolContract $unnamed): bool => $unnamed !== $tool));

                continue;
            }

            unset($this->runnable[$name]);
            $this->pendingToolChanges[] = ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => $name]];
        }
    }

    /**
     * Compacts the conversation before Claude's next turn (the `compact-2026-09-04` beta): once the current turn and
     * its tool calls are done, the runner asks for a summary and the history becomes the response. On the last turn it
     * compacts and stops, unless that turn ended with tool calls that were never run or `max_iterations` ended the run
     * first. The response is yielded with a `compaction` stop reason and doesn't count towards `max_iterations`; called
     * while handling it, this does nothing. The API compacts no conversation in which a call ran on (`ToolRunning`), ended since
     * or not: it throws then, and one asked for before isn't sent. Use the threshold compaction edit there.
     *
     * @param  array<string, mixed>|null  $compaction  what `create()` takes as `compaction`; `['type' => 'summarize']`
     */
    public function compactBeforeNextTurn(?array $compaction = null): void
    {
        if ($this->compacting) {
            return;
        }

        if (RunningCalls::everIn($this->messagesOf($this->history()))) {
            throw new LogicException('compactBeforeNextTurn() can\'t be used once a call has run on, which the API refuses: compact at a token threshold instead (the compact_20260112 edit of `context_management`).');
        }

        self::assertNoCompactionEdit($this->getParams()['context_management'] ?? null);
        $this->pendingCompaction = $compaction ?? ['type' => 'summarize'];
    }

    /**
     * The current parameters, as `setMessagesParams()` takes them: the fields, the history in `messages`, the `tools`
     * as given and `max_iterations`. Once the run is over, the history ends with whatever came of a call that ran on, unless the run
     * stopped where a server tool paused the turn, which takes no message: finish the call on the next run then.
     *
     * @return array<string, mixed>
     */
    public function getParams(): array
    {
        $fields = $this->thread === null ? [...$this->fields, 'tools' => $this->tools === [] ? null : $this->tools] : $this->thread->parameters();

        return array_filter([...$fields, 'messages' => $this->messagesToKeep(), 'max_iterations' => $this->maxIterations], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The history, with what came of the calls that ran on once the run is over: as the thread has it, or as a caller who left
     * the loop with a turn taken over made it. A turn a server tool paused takes no message.
     *
     * @return list<array<array-key, mixed>|CreateResponse>
     */
    private function messagesToKeep(): array
    {
        $history = $this->history();
        $turn = self::lastTurn($history);

        if (! $this->over || $this->goesOn !== null || (is_array($turn['content'] ?? null) && self::callsOf($turn) === [] && MessageThread::waitsForServer($turn['content']))) {
            return $history;
        }

        if ($this->thread !== null && $this->messagesWithoutReply === null) {
            return $this->thread->messagesWithResults();
        }

        $messages = self::messageList($history);
        $brought = $this->thread === null ? MessageThread::withResults($messages, $this->definitions(), clone $this->calls) : $this->thread->bringTo($messages);

        return ($brought['sent'] ?? []) === [] ? $history : $brought['messages'];
    }

    /**
     * Sends one turn: the thread's, or the whole history.
     *
     * @return TItem
     */
    protected function sendTurn(): mixed
    {
        return $this->thread === null ? $this->request($this->requestParameters()) : $this->threadTurn($this->thread, []);
    }

    /**
     * Sends a request that holds the whole history.
     *
     * @param  array<string, mixed>  $parameters
     * @return TItem
     */
    abstract protected function request(array $parameters): mixed;

    /**
     * Sends a thread's next turn, with these fields for that turn only.
     *
     * @param  array<string, mixed>  $parameters
     * @return TItem
     */
    abstract protected function threadTurn(MessageThread $thread, array $parameters): mixed;

    /**
     * The reply a turn holds: the response, or a stream's message once it's read to its end.
     *
     * @param  TItem  $item
     */
    abstract protected function reply(mixed $item): CreateResponse;

    /**
     * Runs a call of the current reply now, before the reply is done, unless it has run: the result waits for the loop.
     *
     * @param  array<array-key, mixed>  $call
     * @return array<string, mixed>
     */
    protected function startCall(array $call): array
    {
        $id = self::idOf($call);

        return $this->ran[$id] ??= $this->run($call, $this->availableToolNames());
    }

    /**
     * Throws again what a toolset set up or driven wrong threw: no call runs after it, and the one it came from never twice,
     * though the caller caught it and went on.
     */
    private function stopOnMisuse(): void
    {
        if ($this->misuse !== null) {
            throw $this->misuse;
        }
    }

    /**
     * Whether a call of the current reply has run.
     */
    protected function hasRun(string $id): bool
    {
        return isset($this->ran[$id]);
    }

    /**
     * The calls the current turn's earlier parts left to answer, when it goes on from a paused reply, and whether each has
     * run: null for one that hasn't, else whether it failed.
     *
     * @return list<array{call: array<array-key, mixed>, failed: bool|null}>
     */
    protected function earlierCalls(): array
    {
        return array_map(fn (array $call): array => [
            'call' => self::call($call),
            'failed' => $this->hasRun(self::idOf($call)) ? ($this->ran[self::idOf($call)]['is_error'] ?? false) === true : null,
        ], self::toolCalls($this->earlier));
    }

    /**
     * Whether an earlier part of the current turn handed it to a fallback model.
     */
    protected function fellBackEarlier(): bool
    {
        return in_array('fallback', array_column(array_filter($this->earlier, is_array(...)), 'type'), true);
    }

    /**
     * Called once the run has ended, or the caller stopped it.
     */
    protected function stopped(): void {}

    /**
     * @return array<string, mixed>
     */
    private function requestParameters(): array
    {
        $tools = $this->definitions();
        // a turn a token resumes goes back as it came; the ones before it, and any other history, without what can't
        $turn = isset($this->goesOn) && $this->goesOn->resumptionToken() !== null ? count($this->messages) - self::partsAt($this->messages, count($this->messages)) : count($this->messages);
        $messages = [...MessageThread::withoutRefusedParts(array_slice($this->messages, 0, $turn)), ...array_slice($this->messages, $turn)];
        $parameters = array_filter([...$this->fields, 'messages' => $messages, 'tools' => $tools === [] ? null : $tools], fn (mixed $value): bool => $value !== null);

        return $this->goesOn === null ? $parameters : MessageThread::goingOn($parameters, $this->goesOn);
    }

    /**
     * @return list<array<array-key, mixed>|CreateResponse>
     */
    private function history(): array
    {
        return $this->messagesWithoutReply ?? $this->thread?->messages() ?? $this->messages;
    }

    /**
     * Runs the last assistant message's tool calls and puts their results in the history.
     */
    private function answerOnThread(MessageThread $thread): bool
    {
        $thread->assertNextTurnCanBeSent();

        $messages = $thread->messages();
        $answer = $this->answer(self::lastTurn($messages, self::afterTheLastReply($messages)));

        if ($answer === null) {
            return false;
        }

        $this->addResults($answer);

        return true;
    }

    /**
     * Puts a turn's results straight after it, ahead of what was added since. The history is read here, once the calls have
     * run: a tool can append to the thread, or replace the messages, as it runs. The turn is the last one that holds a call
     * these answer; a result whose call it no longer holds, or that a later message has given already, doesn't go.
     *
     * @param  array{role: 'user', content: list<array<string, mixed>>}  $answer
     */
    private function addResults(array $answer): void
    {
        $messages = $this->history();
        $answered = array_filter(array_column($answer['content'], 'tool_use_id'), is_string(...));
        $next = count($messages);

        // turn by turn, each with every part of it
        while ($next > 0 && array_intersect(array_map(self::idOf(...), self::callsOf(self::lastTurn($messages, $next))), $answered) === []) {
            $next -= max(1, self::partsAt($messages, $next));
        }

        $calls = array_map(self::idOf(...), self::callsOf(self::lastTurn($messages, $next)));
        $given = array_column(array_filter(self::blocksOf(array_slice($messages, $next)), is_array(...)), 'tool_use_id');
        $answer['content'] = array_values(array_filter($answer['content'], fn (array $result): bool => in_array($result['tool_use_id'] ?? null, $calls, true) && ! in_array($result['tool_use_id'] ?? null, $given, true)));

        if ($next > 0 && $answer['content'] !== []) {
            if ($next === count($messages)) {
                // at the end, the thread's own copy of the turn stays as it is, a reply with its response
                $this->add([$answer]);
            } else {
                array_splice($messages, $next, 0, [$answer]);
                $this->messages = self::messageList($messages);
                $this->thread?->setMessages($messages);
            }
        }

        // what the calls pushed follows a result the thread's holder gave, too
        $this->resultsAreIn($next > 0 ? self::blocksOf(array_slice($this->history(), $next)) : []);
    }

    /**
     * The place right after a history's last assistant turn, 0 when it has none.
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $history
     */
    private static function afterTheLastReply(array $history): int
    {
        $next = count($history);

        while ($next > 0 && is_array($history[$next - 1]) && ($history[$next - 1]['role'] ?? null) !== 'assistant') {
            $next--;
        }

        return $next;
    }

    /**
     * How many assistant messages in a row a history's first `$end` ones end in: the parts of one turn, each paused reply's
     * and the one that went on with it.
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $history
     */
    private static function partsAt(array $history, int $end): int
    {
        $parts = 0;

        while ($parts < $end && ($history[$end - $parts - 1] instanceof CreateResponse || ($history[$end - $parts - 1]['role'] ?? null) === 'assistant')) {
            $parts++;
        }

        return $parts;
    }

    /**
     * The assistant turn a history, or its first `$end` messages, ends in, its parts as one message; null when it ends in
     * none.
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $history
     * @return array<array-key, mixed>|null
     */
    private static function lastTurn(array $history, ?int $end = null): ?array
    {
        $end ??= count($history);
        $turn = array_map(MessageThread::messageParameter(...), array_slice($history, $end - self::partsAt($history, $end), self::partsAt($history, $end)));

        // one message goes as it is, its content a text too
        return count($turn) < 2 ? $turn[0] ?? null : ['role' => 'assistant', 'content' => self::blocksOf($turn)];
    }

    /**
     * The current reply as its turn's one message, after the blocks of the parts before it.
     *
     * @param  list<mixed>  $earlier
     * @return array<array-key, mixed>
     */
    private static function joined(array $earlier, CreateResponse $reply): array
    {
        $message = MessageThread::messageParameter($reply);

        return $earlier === [] ? $message : ['role' => 'assistant', 'content' => [...$earlier, ...self::blocksOf([$message])]];
    }

    /**
     * The blocks of the messages after a turn, where its results are.
     *
     * @param  list<array<array-key, mixed>|CreateResponse>  $messages
     * @return list<mixed>
     */
    private static function blocksOf(array $messages): array
    {
        $blocks = [];

        foreach ($messages as $message) {
            array_push($blocks, ...(is_array($message) && is_array($message['content'] ?? null) ? array_values($message['content']) : []));
        }

        return $blocks;
    }

    /**
     * The client tool calls an assistant message leaves to answer, none for any other.
     *
     * @param  array<array-key, mixed>|CreateResponse|null  $message
     * @return list<array<array-key, mixed>>
     */
    private static function callsOf(array|CreateResponse|null $message): array
    {
        $content = $message instanceof CreateResponse ? $message->content : (($message['role'] ?? null) === 'assistant' ? $message['content'] ?? null : null);

        return is_array($content) ? self::toolCalls($content) : [];
    }

    /**
     * @param  array<array-key, mixed>  $call
     */
    private static function idOf(array $call): string
    {
        return is_string($call['id'] ?? null) ? $call['id'] : '';
    }

    /**
     * Adds messages to the history as the runner's own: `pushMessages()` would mark it as the caller's.
     *
     * @param  list<array<array-key, mixed>>  $messages
     */
    private function add(array $messages): void
    {
        array_push($this->messages, ...$messages);
        $this->thread?->append(...$messages);
    }

    /**
     * These results are in the history, so what their calls pushed can follow them.
     *
     * @param  array<array-key, mixed>  $results
     */
    private function resultsAreIn(array $results): void
    {
        foreach ($results as $result) {
            $id = is_array($result) && is_string($result['tool_use_id'] ?? null) ? $result['tool_use_id'] : null;

            if ($id !== null && isset($this->pushedByCalls[$id])) {
                array_push($this->afterResults, ...$this->pushedByCalls[$id]);
                unset($this->pushedByCalls[$id]);
            }
        }
    }

    /**
     * The user message answering an assistant turn's tool calls, made once for the current reply: `generateToolResponse()`
     * and the loop share it.
     *
     * @param  array<array-key, mixed>|null  $message
     * @return array{role: 'user', content: list<array<string, mixed>>}|null
     */
    private function answer(?array $message): ?array
    {
        if ($message === null) {
            return null;
        }

        if ($this->answeredFor === null || ! MessageThread::sameMessage($this->answeredFor, $message)) {
            $results = $this->results($message);
            $this->toolResponse = $results === null ? null : ['role' => 'user', 'content' => $results];
            $this->answeredFor = $message;
        }

        return $this->toolResponse;
    }

    private function forgetAnswer(): void
    {
        $this->toolResponse = $this->answeredFor = null;
    }

    /**
     * The `tool_result` blocks answering an assistant message's client tool calls (never a server tool's), each tool
     * dispatched on its `name` and `toolset_name` together; null when it calls none.
     *
     * @param  array<array-key, mixed>  $message
     * @return list<array<string, mixed>>|null
     */
    private function results(array $message): ?array
    {
        // a copy of a reply whose calls never run, put in the history by the caller, answers nothing either; a wait is
        // answered by the next request, which knows what still runs
        $calls = array_filter($this->withoutWaits(self::callsOf($message)), fn (array $call): bool => ! isset($this->neverRun[self::idOf($call)]));

        if ($calls === []) {
            return null;
        }

        $available = $this->availableToolNames();
        $failed = [];
        $results = [];

        foreach ($calls as $call) {
            $id = self::idOf($call);
            $family = is_string($call['toolset_name'] ?? null) ? $call['toolset_name'] : null;

            // a toolset's calls run in Claude's order, and stop at its first failure in the turn, as the SDKs' runners do
            if ($family !== null && isset($failed[$family]) && ! isset($this->ran[$id])) {
                $results[] = $this->answered($call, self::errorResult($call, $family === 'computer' ? 'Not executed: an earlier computer action in this turn failed.' : 'Not executed: an earlier action in this turn failed.'), null);

                continue;
            }

            $result = $this->ran[$id] ??= $this->run($call, $available);

            // a toolset nobody handles (its not-found answer) halts nothing
            if ($family !== null && ($result['is_error'] ?? false) === true && $this->handler(self::call($call), $available) !== null) {
                $failed[$family] = true;
            }

            $results[] = $result;
        }

        return $results;
    }

    /**
     * The client tool calls a turn's content leaves to answer, in Claude's order: never a server tool's, nor one before
     * the last `fallback` block, which a refused model made and the model that answered never read (the docs: leave it
     * out and send no `tool_result` for it). Their inputs are as decoded, as `call()` takes them.
     *
     * @param  array<array-key, mixed>  $content
     * @return list<array<array-key, mixed>>
     */
    private static function toolCalls(array $content): array
    {
        $calls = [];

        foreach ($content as $block) {
            $block = $block instanceof CreateResponseContent ? $block->toArray() : $block;
            $type = is_array($block) ? $block['type'] ?? null : null;

            if ($type === 'fallback') {
                $calls = [];
            } elseif (is_array($block) && $type === 'tool_use') {
                $calls[] = $block;
            }
        }

        return $calls;
    }

    /**
     * A `tool_use` block as a tool and the callbacks get it: its input in plain arrays (an empty one an `ArrayObject`, as a
     * reply gives it), where the history keeps the empty objects inside it.
     *
     * @param  array<array-key, mixed>  $block
     * @return array<array-key, mixed>
     */
    protected static function call(array $block): array
    {
        $input = $block['input'] ?? null;
        $input = $input instanceof ArrayObject ? $input->getArrayCopy() : $input;

        return is_array($input) ? [...$block, 'input' => $input === [] ? new ArrayObject : EmptyObjects::plain($input)] : $block;
    }

    /**
     * @param  array<array-key, mixed>  $call
     * @param  array<string, true>  $available
     * @return array<string, mixed>
     */
    private function run(array $call, array $available): array
    {
        $this->stopOnMisuse();
        // an MCP server gets the input as Claude wrote it, its empty objects with it (a copy, since the history holds them);
        // everything else gets plain arrays
        $decoded = [...$call, 'input' => EmptyObjects::copy($call['input'] ?? null)];
        $call = self::call($call);
        $name = is_string($call['name'] ?? null) ? $call['name'] : '';
        $tool = $this->handler($call, $available);
        $error = null;

        if ($tool === null) {
            $result = self::errorResult($call, is_string($call['toolset_name'] ?? null) ? "Error: Toolset '".self::quotedName($call['toolset_name'])."' member '".self::quotedName($name)."' not found" : "Error: Tool '{$name}' not found");
        } else {
            $answer = function () use ($tool, $call, $decoded, &$error): array {
                try {
                    return $tool->result($tool instanceof McpTool ? $decoded : $call);
                } catch (ToolsetException $e) {
                    // a toolset set up or driven wrong: the run stops, as the SDKs' toolset usage errors stop it
                    throw $this->misuse = $e;
                } catch (ToolError $e) {
                    // a handler's answer, as `Tool::result()` makes it: its content, and no exception for onToolCall()
                    return self::errorResult($call, $e->resultContent());
                } catch (Throwable $e) {
                    // as the official runners do: the message reaches Claude, and onToolCall() the exception
                    $error = $e;

                    return self::errorResult($call, ToolError::messageOf($e));
                }
            };

            $calling = $this->calling;
            $this->calling = self::idOf($call);
            // its job can end before its result is in the history
            $this->callStarted($this->calling);

            try {
                $result = $this->spans?->toolCall($call, $tool->toArray(), $answer) ?? $answer();
            } finally {
                $this->calling = $calling;
            }

            if (($result['status'] ?? null) === 'running') {
                $result = $this->ranOn($call, $result);
            }
        }

        return $this->answered($call, $result, $error);
    }

    /**
     * The result of a call that runs on: the only one of a call code execution made, which can't, and one the API refuses
     * without the wait tool.
     *
     * @param  array<array-key, mixed>  $call
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function ranOn(array $call, array $result): array
    {
        if (MessageThread::waitsForServer([$call])) {
            // its job can have ended already
            return ($this->thread === null ? $this->calls->takeOutcome(self::idOf($call)) : $this->thread->takeOutcome(self::idOf($call))) ?? array_diff_key($result, ['status' => true]);
        }

        if (! RunningCalls::canWait($this->definitions())) {
            $name = is_string($call['name'] ?? null) ? $call['name'] : '';

            throw $this->misuse = new InvalidArgumentException("The [{$name}] tool answered that it's still running, which the API takes only with the wait tool: add a WaitTool to the run's tools.");
        }

        return $result;
    }

    /**
     * Keeps a call's result and hands it to the onToolCall() callbacks, one a toolset skipped after an earlier failure
     * too. It's kept first: the call isn't run again when a callback throws and the caller goes on.
     *
     * @param  array<array-key, mixed>  $call
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function answered(array $call, array $result, ?Throwable $error): array
    {
        $call = self::call($call);
        $id = self::idOf($call);
        $this->ran[$id] = $result;

        $calling = $this->calling;
        $this->calling = $id;

        try {
            foreach ($this->onToolCall as $callback) {
                $callback($call, $result, $error);
            }
        } finally {
            $this->calling = $calling;
        }

        return $result;
    }

    /**
     * A name from Claude, for a refusal's text: one line, quotes and runs of spaces folded, at most 200 characters.
     */
    private static function quotedName(string $name): string
    {
        $name = (string) preg_replace('/[\p{Cc}\x{061C}\x{2028}\x{2029}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', preg_match('//u', $name) === 1 ? $name : '?');

        $name = trim((string) preg_replace("/['\\s]+/u", ' ', $name));

        return preg_match('/^.{0,200}/us', $name, $match) === 1 ? $match[0] : $name;
    }

    /**
     * The tool a call goes to: the available one of its name, then the first unnamed handler (a toolset's) that takes it.
     *
     * @param  array<array-key, mixed>  $call
     * @param  array<string, true>|null  $available
     */
    private function handler(array $call, ?array $available = null): ?ToolContract
    {
        $available ??= $this->availableToolNames();
        $name = is_string($call['name'] ?? null) ? $call['name'] : '';

        foreach (isset($available[$name], $this->runnable[$name]) ? [$this->runnable[$name], ...$this->unnamed] : $this->unnamed as $candidate) {
            if ($candidate->handles($call)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A `tool_result` answering the call with an error, its `toolset_name` echoed.
     *
     * @param  array<array-key, mixed>  $call
     * @param  string|array<array-key, mixed>  $content
     * @return array<string, mixed>
     */
    private static function errorResult(array $call, string|array $content): array
    {
        $toolset = is_string($call['toolset_name'] ?? null) ? ['toolset_name' => $call['toolset_name']] : [];

        return ['type' => 'tool_result', 'tool_use_id' => self::idOf($call), 'content' => $content, 'is_error' => true, ...$toolset];
    }

    /**
     * The family of a toolset's definition (`browser` for `browser_toolset_20260801`), or null for any other tool.
     *
     * @param  array<array-key, mixed>  $definition
     */
    private static function toolsetFamily(array $definition): ?string
    {
        return is_string($definition['type'] ?? null) && preg_match('/^([a-z]+)_toolset_\d{8}$/', $definition['type'], $match) === 1 ? $match[1] : null;
    }

    /**
     * The names of the tools Claude may call now: the runnable ones, folded over the history's `tool_addition` and
     * `tool_removal` blocks (in `system` messages, and in a compaction block's `tool_changes`), then the changes still
     * to send. A removed tool's call behaves as a call to one never defined.
     *
     * @return array<string, true>
     */
    private function availableToolNames(): array
    {
        $available = array_fill_keys(array_keys($this->runnable), true);

        foreach ([...$this->history(), ['role' => 'system', 'content' => $this->pendingToolChanges]] as $message) {
            $role = $message instanceof CreateResponse ? 'assistant' : ($message['role'] ?? null);
            $content = $message instanceof CreateResponse ? $message->toArray()['content'] : ($message['content'] ?? null);

            foreach (is_array($content) ? $content : [] as $block) {
                if (! is_array($block)) {
                    continue;
                }

                if ($role === 'system') {
                    foreach (($block['type'] ?? null) === 'mid_conv_system' && is_array($block['content'] ?? null) ? $block['content'] : [$block] as $change) {
                        self::applyToolChange($change, $available);
                    }
                } elseif ($role === 'assistant' && ($block['type'] ?? null) === 'compaction' && is_array($block['tool_changes'] ?? null)) {
                    foreach ($block['tool_changes'] as $change) {
                        self::applyToolChange($change, $available);
                    }
                }
            }
        }

        return $available;
    }

    /**
     * @param  array<string, true>  $available
     */
    private static function applyToolChange(mixed $change, array &$available): void
    {
        if (! is_array($change) || ! in_array($change['type'] ?? null, ['tool_addition', 'tool_removal'], true)) {
            return;
        }

        $tool = is_array($change['tool'] ?? null) ? $change['tool'] : [];
        $name = match ($tool['type'] ?? null) {
            'tool_reference' => $tool['name'] ?? null,
            // not every definition has a name (a toolset), and those are never run here
            'tool_definition' => is_array($tool['definition'] ?? null) ? $tool['definition']['name'] ?? null : null,
            default => null,
        };

        if (! is_string($name)) {
            return;
        }

        if ($change['type'] === 'tool_removal') {
            unset($available[$name]);
        } else {
            $available[$name] = true;
        }
    }

    /**
     * Sends what waits for its place: what the calls pushed as they ran, then the tool changes in a `system` message.
     * Neither goes while the last turn is paused (it goes back unchanged) or takes nothing but its results.
     */
    private function sendWhatWaits(bool $paused): void
    {
        if (($this->afterResults === [] && $this->pendingToolChanges === []) || $paused || $this->takesResultsAlone()) {
            return;
        }

        $this->add([...$this->afterResults, ...($this->pendingToolChanges === [] ? [] : [['role' => 'system', 'content' => $this->pendingToolChanges]])]);
        $this->afterResults = $this->pendingToolChanges = [];
    }

    /**
     * Whether the last assistant turn has to be answered with its results and nothing after them: it has a call code
     * execution made (its `caller`), or a server or MCP tool still running, its result due in the next reply. A refused
     * model's, before the last `fallback` block, isn't answered.
     */
    private function takesResultsAlone(): bool
    {
        $history = $this->history();
        $turn = self::lastTurn($history, self::afterTheLastReply($history));

        return is_array($turn['content'] ?? null) && MessageThread::waitsForServer($turn['content']);
    }

    /**
     * Asks for the compaction, yields its turn, and replaces the history with the response. On a thread it goes on a
     * fork, since the summary replaces the history the thread holds, and the fork sends it without a thread, which the API
     * takes no `compaction` with.
     *
     * @param  array<string, mixed>  $compaction
     * @return Generator<int, TItem>
     */
    private function compact(array $compaction): Generator
    {
        // checked again: `context_management` can have changed since it was asked for
        self::assertNoCompactionEdit($this->getParams()['context_management'] ?? null);
        $this->pendingCompaction = null;
        $this->earlier = [];
        $this->forgetAnswer();
        $this->removedByHistory = array_diff_key($this->runnable, $this->availableToolNames());
        $summarized = count($this->history());
        $fields = $this->thread === null ? [] : array_diff_key($this->thread->parameters(), ['messages' => true]);
        $fork = $this->thread?->fork();
        $fork?->stopThreading();
        $this->compacted = true;

        $compacted = $this->current = $fork === null
            ? $this->request([...self::withoutCompactionIncompatible($this->requestParameters()), 'compaction' => $compaction])
            : $this->threadTurn($fork, ['compaction' => $compaction] + self::withoutCompactionIncompatible($fields) + array_fill_keys(array_keys($fields), null));

        $this->compacting = true;

        try {
            yield $compacted;
        } finally {
            $this->compacting = false;
        }

        $this->registerCompaction($this->reply($compacted), $summarized);
    }

    /**
     * A compaction request gets only the compaction block back, never a reply, so the API refuses the fields that only
     * shape a reply; later requests keep them.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withoutCompactionIncompatible(array $parameters): array
    {
        unset($parameters['context_management'], $parameters['stop_sequences'], $parameters['output_format']);

        if (in_array(is_array($parameters['tool_choice'] ?? null) ? $parameters['tool_choice']['type'] ?? null : null, ['any', 'tool'], true)) {
            unset($parameters['tool_choice']);
        }

        $parameters = self::withoutFormat($parameters);

        if (is_array($parameters['fallbacks'] ?? null)) {
            $parameters['fallbacks'] = array_map(fn (mixed $fallback): mixed => is_array($fallback) ? self::withoutFormat($fallback) : $fallback, $parameters['fallbacks']);
        }

        return $parameters;
    }

    /**
     * The request's or a fallback's fields without `output_config.format`.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $fields
     * @return array<TKey, mixed>
     */
    private static function withoutFormat(array $fields): array
    {
        if (is_array($fields['output_config'] ?? null)) {
            unset($fields['output_config']['format']);

            // an empty one would go as `[]`, where the API takes an object
            if ($fields['output_config'] === []) {
                unset($fields['output_config']);
            }
        }

        return $fields;
    }

    /**
     * The compaction response goes back first, as it came, in the place of the messages it summarizes; the messages
     * appended since follow it. A response without a summary leaves the conversation as it is.
     */
    private function registerCompaction(CreateResponse $message, int $summarized): void
    {
        foreach ($message->content as $block) {
            if ($block->type !== 'compaction' || in_array($block->content, [null, ''], true)) {
                continue;
            }

            // the history's tool_removal blocks go with it, so what they took away leaves the map first
            $this->runnable = array_diff_key($this->runnable, $this->removedByHistory);

            $response = ['role' => 'assistant', 'content' => $message->toArray()['content']];
            $appended = array_values(array_filter(array_slice($this->history(), $summarized), fn (array|CreateResponse $other): bool => ! MessageThread::sameMessage($other, $response)));

            // the API takes no signed summary on a thread, so the history goes without one from here
            $this->summarized = $this->summarized || $this->thread?->isThreading() === true;
            $this->thread?->stopThreading();
            $this->thread?->setMessages([$response, ...$appended]);
            $this->messages = [$response, ...self::messageList($appended)];

            return;
        }
    }

    /**
     * The compaction to send now that the run ended on this reply: none when it ends with tool calls never run, since
     * the API can't compact a conversation whose last turn has an unanswered call (a discarded reply's aren't in it, and a
     * thread leaves out a server tool's that was cut off), nor when a refused run taken back leaves no history, nor when the
     * turn isn't over: it holds a resumption token, or was cut with nothing after its thinking or a server tool.
     *
     * @return array<string, mixed>|null
     */
    private function pendingCompactionAfter(CreateResponse $final): ?array
    {
        $calls = MessageThread::discards($final) ? [] : self::callsOf(self::joined($this->earlier, $final));

        if ($calls !== [] || RunningCalls::everIn($this->messagesOf($this->history())) || $final->resumptionToken() !== null || $this->endsMidTurn($final) || $this->history() === [] || ($this->thread === null && $this->takesResultsAlone())) {
            $this->pendingCompaction = null;
        }

        return $this->pendingCompaction;
    }

    /**
     * Whether a reply with resumption on was cut where no summary can be asked for. A thread sends the text it was cut in as
     * its last block; without one the history has only what was complete.
     */
    private function endsMidTurn(CreateResponse $final): bool
    {
        if (! in_array($final->stop_reason, ['max_tokens', 'server_timeout'], true) || $final->stop_details?->resumption === null) {
            return false;
        }

        $history = $this->thread?->parameters()['messages'] ?? $this->messages;
        $message = is_array($history) ? end($history) : null;
        $blocks = is_array($message) && ($message['role'] ?? null) === 'assistant' && is_array($message['content'] ?? null) ? $message['content'] : [];
        $last = end($blocks);
        $type = is_array($last) ? $last['type'] ?? null : null;

        return ! is_string($type) || preg_match('/(thinking|_tool_use|_tool_result)$/', $type) === 1;
    }

    /**
     * Messages and replies as a request's `messages` holds them: a reply as its assistant turn, never the response object,
     * whose own fields aren't a message's.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function messageList(mixed $messages): array
    {
        $list = [];

        foreach (is_array($messages) ? $messages : [] as $message) {
            if (is_array($message) || $message instanceof CreateResponse) {
                $list[] = MessageThread::messageParameter($message);
            }
        }

        return $list;
    }

    /**
     * Whether the caller changed the history while handling the last reply; read through here, since the caller does
     * it between the loop's `yield` and its next line.
     */
    protected function changedByCaller(): bool
    {
        return $this->mutated;
    }

    /**
     * @param  list<array<array-key, mixed>|CreateResponse>  $history
     * @return list<array<array-key, mixed>>
     */
    private function messagesOf(array $history): array
    {
        return array_values(array_filter($history, is_array(...)));
    }

    /**
     * The API takes one tool named `wait`, and only the wait tool lets a call run on.
     *
     * @param  list<ToolContract|array<array-key, mixed>>  $tools
     */
    private static function rejectOtherWait(array $tools): void
    {
        $waits = array_filter(array_map(fn (ToolContract|array $tool): array => $tool instanceof ToolContract ? $tool->toArray() : $tool, $tools), fn (array $tool): bool => ($tool['name'] ?? null) === 'wait');

        if (count($waits) > 1 && RunningCalls::canWait($waits)) {
            throw new InvalidArgumentException('The wait tool goes by the name wait alone: give the other tool of that name another one.');
        }
    }

    /**
     * The entries of a `tools` list the runner takes: `ToolContract`s and plain definitions.
     *
     * @param  array<array-key, mixed>  $tools
     * @return list<ToolContract|array<array-key, mixed>>
     */
    private static function toolList(array $tools): array
    {
        return array_values(array_filter($tools, fn (mixed $tool): bool => $tool instanceof ToolContract || is_array($tool)));
    }

    /**
     * @param  list<ToolContract|array<array-key, mixed>>  $tools
     */
    private function index(array $tools): void
    {
        foreach ($tools as $tool) {
            if (! $tool instanceof ToolContract) {
                continue;
            }

            $name = $tool->toArray()['name'] ?? null;

            if (is_string($name)) {
                $this->runnable[$name] = $tool;
            } else {
                $this->unnamed[] = $tool;
            }
        }
    }

    /**
     * What the run does after a reply. One that still holds a resumption token when the client resumes turns by itself has
     * reached a limit, or the check said no, so the run ends there too.
     */
    private function nextStepFrom(CreateResponse $reply): string
    {
        return $reply->resumptionToken() !== null && MessageThread::autoResumeOf($this->client) !== null ? self::STOP : self::nextStep($reply->stop_reason);
    }

    private static function isPausedAt(CreateResponse $reply): bool
    {
        return $reply->resumptionToken() !== null || self::nextStep($reply->stop_reason) === self::RESUME;
    }

    private static function nextStep(?string $stopReason): string
    {
        return match ($stopReason) {
            'tool_use' => self::RUN_TOOLS,
            // pause_after_compaction hands the turn back before Claude answers; sending it back as it is goes on
            'pause_turn', 'compaction' => self::RESUME,
            // end_turn, stop_sequence, max_tokens, server_timeout, model_context_window_exceeded, refusal,
            // schema_enforcement_failed, and a reason newer than this
            default => self::STOP,
        };
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    private static function rejectCompaction(array $parameters): void
    {
        if (($parameters['compaction'] ?? null) !== null) {
            throw new InvalidArgumentException('A tool runner takes no `compaction`, which every request of the loop would apply: call compactBeforeNextTurn() when the conversation should be compacted.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    private static function rejectThread(array $parameters): void
    {
        if (($parameters['thread'] ?? null) !== null) {
            throw new InvalidArgumentException('A tool runner sets `thread` on each request itself: pass `thread: false` to run without one, or a thread of your own to run over it.');
        }
    }

    private static function assertNoCompactionEdit(mixed $contextManagement): void
    {
        // the compaction request goes without `context_management`, so the API couldn't refuse this there: it would run
        // and bill the compaction, then refuse the next request, where the compaction block and the edit meet
        $edits = is_array($contextManagement) && is_array($contextManagement['edits'] ?? null) ? $contextManagement['edits'] : [];

        foreach ($edits as $edit) {
            if (is_array($edit) && is_string($edit['type'] ?? null) && str_starts_with($edit['type'], 'compact_')) {
                throw new LogicException('compactBeforeNextTurn() can\'t be used while `context_management` has a compaction edit, which the API doesn\'t take beside a compaction block: remove the edit first.');
            }
        }
    }
}
