<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Contracts\SessionCallRecordContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Exceptions\UnserializableResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Threads\ToolOutput;
use Anthropic\Tools\Mcp\McpTool;
use Anthropic\Tools\Tool;
use Anthropic\Tools\WaitTool;
use ArrayObject;
use Closure;
use Generator;
use IteratorAggregate;
use LogicException;
use Throwable;

/**
 * Answers the tool calls of a Managed Agents session with your tools, from `sessions()->events()->toolRunner()`: loop over it
 * for each call it dealt with, a `SessionToolCall`, or call `runUntilDone()`. It ends when the session does, or goes idle
 * with nothing left that a tool of yours can answer: `endedBy()`, `stopReason()` and `waiting()` say how.
 *
 * It holds no stream. Each pass reads the session's status and its whole history, does one thing (a confirmation, a tool and
 * its result) and looks again, so no call is judged on what it read before a tool ran for minutes. With nothing to do it
 * pauses, from 1 to 5 seconds. A call runs once in this process, and once in all with a `record` that outlives it.
 *
 * @implements IteratorAggregate<int, SessionToolCall>
 */
class SessionToolRunner implements IteratorAggregate
{
    /**
     * The seconds without a change after which an idle session isn't expected to go on by itself.
     */
    private const SETTLED = 30;

    private const LONGEST_PAUSE = 5;

    private const LONGEST_PAUSE_AFTER_FAILURE = 10;

    /**
     * The history's page: a result can hold a file, and a page is in memory whole.
     */
    private const PAGE = 200;

    /**
     * @var array<string, ToolContract>
     */
    private array $tools = [];

    private readonly SessionCallRecordContract $record;

    /**
     * @var list<Closure(array<array-key, mixed>, array<string, mixed>, ?Throwable): void>
     */
    private array $onToolCall = [];

    /**
     * @var array<string, bool|string> what `confirm` decided, until the API took it
     */
    private array $decisions = [];

    /**
     * @var array<string, true>
     */
    private array $confirmed = [];

    /**
     * @var array<string, array<string, mixed>> the results the API didn't take yet, for a record that failed to keep them
     */
    private array $unsent = [];

    /**
     * @var array<string, true> the calls yielded as `waiting` or `taken`, each once
     */
    private array $told = [];

    /**
     * @var array<string, true> the calls whose result this run can't get through
     */
    private array $refused = [];

    /**
     * @var list<SessionToolCall> what `runWaiting()` did before a request failed, for its next go to return
     */
    private array $dealt = [];

    /**
     * What a callback of the caller's threw, which is never the API's failure.
     */
    private ?Throwable $thrown = null;

    /**
     * The session as the last pass saw it, and the seconds paused since it changed or this runner did something.
     */
    private string $mark = '';

    private int $quiet = 0;

    /**
     * The seconds paused since the last pass.
     */
    private int $paused = 0;

    private bool $wasRead = false;

    private int $lookedAt = 0;

    /**
     * Whether a request said that the session is no more.
     */
    private bool $isGone = false;

    /**
     * Whether the last go stopped at its time with a call left to run.
     */
    private bool $isCut = false;

    private readonly int $startedAt;

    private int $slept = 0;

    private ?string $endedBy = null;

    private ?string $stopReason = null;

    /**
     * @var list<SessionEvent>
     */
    private array $waiting = [];

    /**
     * @param  list<ToolContract>  $tools
     * @param  (Closure(SessionEvent, string): (bool|string|null))|null  $confirm
     * @param  (Closure(int): void)|null  $sleep
     */
    public function __construct(
        private readonly SessionsContract $sessions,
        private readonly string $sessionId,
        array $tools = [],
        private readonly ?Closure $confirm = null,
        ?SessionCallRecordContract $record = null,
        private readonly int $wait = 0,
        private readonly ?int $timeout = null,
        private readonly int $lostAfter = 900,
        private readonly ?Closure $sleep = null,
    ) {
        foreach ($tools as $tool) {
            $name = $tool instanceof Tool ? $tool->name : $tool->toArray()['name'] ?? null;

            if (! is_string($name) || $tool instanceof WaitTool) {
                throw new InvalidArgumentException('['.get_debug_type($tool)."] answers no custom tool of an agent's: a toolset and the wait tool belong to the Messages API.");
            }

            if (isset($this->tools[$name])) {
                throw new InvalidArgumentException("Two tools are named [{$name}]: a call says only the name.");
            }

            $this->tools[$name] = $tool;
        }

        $this->record = $record ?? new CallsInMemory;
        $this->startedAt = time();
    }

    /**
     * Calls the callback with each call a tool ran for (as a `tool_use` block, with the session's ID as its `session_id`), the
     * `tool_result` it gave, and the exception it threw (a `ToolError` isn't one: it's the answer), before the result is sent.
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
     * @return Generator<int, SessionToolCall, mixed, void>
     */
    public function getIterator(): Generator
    {
        $this->endedBy = null;
        $stopAt = $this->timeout === null ? null : $this->now() + $this->timeout;
        $failures = 0;

        while (true) {
            $asked = 0;

            try {
                foreach ($this->work($stopAt) as $call) {
                    // one at a time, so the keys run on across passes
                    yield $call;
                }

                $failures = 0;
            } catch (Throwable $exception) {
                $asked = $this->waitAfter($exception) ?? throw $exception;
                $failures++;
            }

            if ($this->endedBy !== null) {
                return;
            }

            if ($stopAt !== null && $this->now() >= $stopAt) {
                $this->endedBy = 'timeout';

                return;
            }

            $seconds = $failures === 0 ? min(1 + intdiv($this->quiet, 5), self::LONGEST_PAUSE) : max($asked, min(2 ** ($failures - 1), self::LONGEST_PAUSE_AFTER_FAILURE));
            $seconds = $stopAt === null ? $seconds : min($seconds, $stopAt - $this->now());
            $this->pause($seconds);
            $this->paused = $seconds;
        }
    }

    /**
     * Runs to the end, and says how it ended, as `endedBy()` does.
     */
    public function runUntilDone(): string
    {
        foreach ($this as $_) {
            // the callbacks see each call
        }

        return $this->endedBy ?? 'timeout';
    }

    /**
     * Does everything that waits for it now, without a pause, and returns the calls it dealt with; a failure to reach the API
     * is thrown, and the next go does what's left and returns what this one did too. Inside a `follow()` loop, call it with each event: one process then
     * shows what the agent writes and answers its tools. It asks the API nothing for an event no call can wait behind.
     *
     * @param  SessionEvent|null  $event  the event that came, which the history may not show yet
     * @param  int|null  $seconds  the seconds after which it starts no other call
     * @return list<SessionToolCall>
     */
    public function runWaiting(?SessionEvent $event = null, ?int $seconds = null): array
    {
        if ($event !== null && $event->type !== 'agent.custom_tool_use' && ! in_array($event->type, ['user.tool_confirmation', 'session.status_idle', 'session.thread_status_idle'], true)
            && ! ($event->isToolCall() && ! in_array($event->evaluatedPermission, [null, 'allow', 'deny'], true))) {
            return [];
        }

        $this->endedBy = null;

        foreach ($this->work($seconds === null ? null : $this->now() + $seconds, $event) as $call) {
            $this->dealt[] = $call;
        }

        [$dealt, $this->dealt] = [$this->dealt, []];

        return $dealt;
    }

    /**
     * How it ended: `terminated` (the session is over), `idle` (the agent's turn ended; `stopReason()` says why),
     * `requires_action` (every call left waits for someone else: `waiting()`) or `timeout`. Null while it hasn't, and when the
     * loop was left.
     */
    public function endedBy(): ?string
    {
        return $this->endedBy;
    }

    /**
     * Why the session was idle when the runner ended: `end_turn`, `requires_action`, `budget_reached`, `retries_exhausted`, ...
     */
    public function stopReason(): ?string
    {
        return $this->stopReason;
    }

    /**
     * The calls the session waits for that this runner left, as of its last pass: for a decision, for a tool it doesn't have, for
     * the result of one that runs on, or for another run.
     *
     * @return list<SessionEvent>
     */
    public function waiting(): array
    {
        return $this->waiting;
    }

    /**
     * Whether `runWaiting()` stopped at its `$seconds` with a call of its own left to run.
     *
     * @internal for the Laravel package's queued runner
     */
    public function isCut(): bool
    {
        return $this->isCut;
    }

    /**
     * What the passes so far learned, for a runner in another process to go on from.
     *
     * @internal for the Laravel package's queued runner
     *
     * @return array{mark: string, quiet: int, told: list<string>, refused: list<string>}
     */
    public function state(): array
    {
        return ['mark' => $this->mark, 'quiet' => $this->quiet, 'told' => array_map(strval(...), array_keys($this->told)), 'refused' => array_map(strval(...), array_keys($this->refused))];
    }

    /**
     * @internal for the Laravel package's queued runner
     *
     * @param  array{mark: string, quiet: int, told: list<string>, refused: list<string>}  $state
     * @param  int  $paused  the seconds since that state
     * @return $this
     */
    public function resumeFrom(array $state, int $paused): static
    {
        $this->mark = $state['mark'];
        $this->quiet = $state['quiet'];
        $this->told = array_fill_keys($state['told'], true);
        $this->refused = array_fill_keys($state['refused'], true);
        $this->paused = $paused;
        $this->wasRead = $state['mark'] !== '';

        return $this;
    }

    /**
     * The Unix time; pauses count even when `$sleep` doesn't take them, as a fake's doesn't.
     */
    protected function now(): int
    {
        return max(time(), $this->startedAt + $this->slept);
    }

    private function pause(int $seconds): void
    {
        $this->slept += $seconds;

        if ($this->sleep !== null) {
            ($this->sleep)($seconds);
        } else {
            sleep(max(0, $seconds));
        }
    }

    /**
     * Passes until one finds nothing to do.
     *
     * @param  int|null  $stopAt  the time from which no other call is started
     * @param  SessionEvent|null  $given  an event the history may not show yet
     * @return Generator<int, SessionToolCall, mixed, void>
     */
    private function work(?int $stopAt, ?SessionEvent $given = null): Generator
    {
        $this->isCut = $this->isGone = false;

        while (true) {
            $calls = $this->look($given);

            if ($calls === null) {
                return;
            }

            $did = false;
            $open = $calls->open();

            // whoever a call waits for hears it before a tool that can take minutes
            foreach ($open as $id => $call) {
                $event = $this->eventOf($call);

                if ($call->needsConfirmation() && ! isset($this->confirmed[$id])) {
                    $decision = $this->decisions[$id] ?? $this->decide($event);

                    if ($decision !== null) {
                        $this->decisions[$id] = $decision;
                        $sent = $this->sendDecision($id, $decision);
                        $did = $did || $sent !== null;

                        if ($this->isGone()) {
                            $this->over();

                            return;
                        }

                        // its own tool's call is told once the tool ran
                        if ($sent !== null && ($decision !== true || ! $this->owns($event))) {
                            yield new SessionToolCall($event, $decision === true ? SessionToolCall::ALLOWED : SessionToolCall::DENIED, $sent);
                        }

                        continue;
                    }
                } elseif ($call->needsConfirmation() || $this->owns($event)) {
                    continue;
                }

                yield from $this->tell(SessionToolCall::WAITING, $id, $event, $call->needsConfirmation());
            }

            [$states, $taken, $answered] = $this->statesOf($open);

            foreach (array_intersect_key($open, $taken) as $id => $call) {
                yield from $this->tell(SessionToolCall::TAKEN, $id, $this->eventOf($call));
            }

            // a person asked by `confirm`, or whoever got a call above, can have taken minutes
            if ($this->now() > $this->lookedAt) {
                $calls = $this->look($given);

                if ($calls === null) {
                    return;
                }

                $open = $calls->open();
                [$states, $taken, $answered] = $this->statesOf($open);
            }

            foreach ($open as $id => $call) {
                $event = $this->eventOf($call);
                $state = $states[$id] ?? null;

                if ($call->needsConfirmation() || ! $this->owns($event) || isset($taken[$id]) || isset($answered[$id]) || ($state['state'] ?? null) === 'running'
                    || $calls->isBehind($id, $this->owns(...), $taken)) {
                    continue;
                }

                if ($stopAt !== null && $this->now() >= $stopAt) {
                    $this->isCut = true;
                    $this->waiting = $this->left($open, $answered);

                    return;
                }

                // another run may have started it since, which the next pass sees
                if ($state !== null || $this->start($id)) {
                    yield $this->answer($id, $event, $state);

                    // here, and not at the next look, which can still show a session that takes nothing
                    if ($this->isGone()) {
                        $this->over();

                        return;
                    }
                }

                $did = true;

                break;
            }

            if (! $did) {
                $this->waiting = $this->left($open, $answered);
                $this->judge($calls, $answered, $taken !== []);

                return;
            }

            $this->quiet = 0;
        }
    }

    /**
     * What the session says now; null when it's over.
     */
    private function look(?SessionEvent $given): ?SessionCalls
    {
        try {
            // the status comes first: a thread that was at work then may have made a call by the time it's idle
            $session = $this->sessions->retrieve($this->sessionId);
            $calls = new SessionCalls($session->asyncTools === 'enabled');

            foreach ($this->sessions->events()->iterate($this->sessionId, ['types' => SessionCalls::TYPES, 'limit' => self::PAGE]) as $event) {
                $calls->add($event);
            }
        } catch (ErrorException $exception) {
            // deleted between two passes
            if ($this->wasRead && $exception->getStatusCode() === 404) {
                return $this->over();
            }

            throw $exception;
        }

        $this->wasRead = true;
        $this->lookedAt = $this->now();

        if ($session->status === 'terminated' || $calls->ended) {
            return $this->over();
        }

        if ($given !== null) {
            $calls->add($given);
        }

        $mark = $session->status.' '.$calls->mark();
        $this->quiet = $mark === $this->mark ? $this->quiet + $this->paused : 0;
        $this->paused = 0;
        $this->mark = $mark;
        $this->stopReason = $session->status === 'idle' ? $calls->stopReason() : null;

        return $calls;
    }

    private function over(): null
    {
        $this->endedBy = 'terminated';
        $this->stopReason = null;
        $this->waiting = [];

        return null;
    }

    /**
     * @param  array<string, SessionCall>  $open
     * @param  array<string, true>  $answered
     * @return list<SessionEvent>
     */
    private function left(array $open, array $answered): array
    {
        return array_values(array_map($this->eventOf(...), array_diff_key($open, $answered)));
    }

    /**
     * Ends the run when nothing is left to do and nothing is about to come.
     *
     * @param  array<string, true>  $answered
     */
    private function judge(SessionCalls $calls, array $answered, bool $isTaken): void
    {
        // a status and an idle can each be a moment ahead of the other, so one look alone ends nothing
        if (! str_starts_with($this->mark, 'idle ') || $this->quiet < 1 || $isTaken || $calls->hasRunAtWork()) {
            return;
        }

        if (($this->quiet < self::SETTLED && $calls->goesOn($answered, $this->confirmed)) || ($this->waiting !== [] && $this->quiet < $this->wait)) {
            return;
        }

        $this->endedBy = $this->stopReason === 'requires_action' ? 'requires_action' : 'idle';
    }

    /**
     * @return Generator<int, SessionToolCall, mixed, void>
     */
    private function tell(string $outcome, string $id, SessionEvent $event, bool $needsConfirmation = false): Generator
    {
        // a call can wait for a person first, and then for whoever has its tool
        $told = "{$outcome} {$id}".($needsConfirmation ? ' ?' : '');

        if (! isset($this->told[$told])) {
            $this->told[$told] = true;

            yield new SessionToolCall($event, $outcome, needsConfirmation: $needsConfirmation);
        }
    }

    /**
     * What the record says of the runner's own calls, and which of them another run has, and which are answered as far as this
     * run goes.
     *
     * @param  array<string, SessionCall>  $open
     * @return array{array<string, array{state: string, lost_at?: int, result?: array<string, mixed>}>, array<string, true>, array<string, true>}
     */
    private function statesOf(array $open): array
    {
        $states = $taken = $answered = [];

        foreach ($open as $id => $call) {
            if (! $this->owns($this->eventOf($call))) {
                continue;
            }

            /** @var array{state: string, lost_at?: int, result?: array<string, mixed>}|null $state */
            $state = isset($this->unsent[$id]) ? ['state' => 'result', 'result' => $this->unsent[$id]] : $this->record->find($id);

            if ($state === null) {
                continue;
            }

            $states[$id] = $state;

            if ($state['state'] === 'started' && $this->now() < ($state['lost_at'] ?? 0)) {
                $taken[$id] = true;
            }

            if ($state['state'] === 'sent' || isset($this->refused[$id])) {
                $answered[$id] = true;
            }
        }

        return [$states, $taken, $answered];
    }

    private function start(string $id): bool
    {
        if ($this->record->start($id, ['state' => 'started', 'lost_at' => $this->now() + $this->lostAfter])) {
            return true;
        }

        if ($this->record->find($id) === null) {
            throw new LogicException('The record ['.get_debug_type($this->record)."] said that the call [{$id}] was started, but has nothing on it: it keeps nothing, so the call could run again and again. No tool was run.");
        }

        return false;
    }

    /**
     * Runs a call's tool, unless a run before this one did, and sends the result.
     *
     * @param  array{state: string, lost_at?: int, result?: array<string, mixed>}|null  $state
     */
    private function answer(string $id, SessionEvent $event, ?array $state): SessionToolCall
    {
        $result = $state['result'] ?? null;

        if ($state === null) {
            [$call, $block, $error] = $this->run($event);
            $runsOn = ($block['status'] ?? null) === 'running';
            $result = $runsOn ? null : SessionResult::from($id, $block);
            $failure = $this->note($id, $result);

            foreach ($this->onToolCall as $callback) {
                $this->called(fn () => $callback($call, $block, $error));
            }
        } elseif ($result === null) {
            $result = SessionResult::error($id, "The run of tool '{$event->name}' was lost: it may have done some or all of its work, and its outcome is unknown.");
            $failure = $this->note($id, $result);
        }

        $told = $result === null ? new SessionToolCall($event, SessionToolCall::RUNNING) : $this->sendResult($id, $event, $result);

        return isset($failure) ? throw $failure : $told;
    }

    /**
     * Notes a result, or that the call runs on; returns what stopped the record, since the session waits for the result all the
     * same, so it goes out first.
     *
     * @param  array<string, mixed>|null  $result
     */
    private function note(string $id, ?array $result): ?Throwable
    {
        if ($result !== null) {
            $this->unsent[$id] = $result;
        }

        try {
            $this->record->put($id, $result === null ? ['state' => 'running'] : ['state' => 'result', 'result' => $result]);
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>, Throwable|null} the call as a `tool_use` block, its `tool_result` and what
     *                                                                           the tool threw
     */
    private function run(SessionEvent $event): array
    {
        $tool = $this->tools[$event->name ?? ''];
        $input = $event->input ?? [];
        $call = ['type' => 'tool_use', 'id' => $event->id, 'name' => $event->name, 'input' => $input === [] ? new ArrayObject : $input, 'session_id' => $this->sessionId];
        $error = null;

        try {
            // an MCP server gets the input as Claude wrote it, its empty objects with it
            $block = $tool->result($tool instanceof McpTool ? [...$call, 'input' => EmptyObjects::copy($event->toArray()['input'] ?? [])] : $call);
        } catch (ToolError $exception) {
            $block = ['type' => 'tool_result', 'tool_use_id' => $event->id, 'content' => $exception->resultContent(), 'is_error' => true];
        } catch (Throwable $exception) {
            // as the Messages runner does: Claude gets the message, onToolCall() the exception
            $error = $exception;
            $block = ['type' => 'tool_result', 'tool_use_id' => $event->id, 'content' => ToolError::messageOf($exception), 'is_error' => true];
        }

        return [$call, $block, $error];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function sendResult(string $id, SessionEvent $event, array $result): SessionToolCall
    {
        try {
            $sent = $this->sessions->events()->send($this->sessionId, ['events' => [$result]]);
        } catch (ErrorException $exception) {
            if ($this->isGoneAfter($exception)) {
                return new SessionToolCall($event, SessionToolCall::CLOSED, $result);
            }

            // the call stays open after a refusal, so it needs a result
            $refused = $result;
            $result = SessionResult::error($id, "The API refused the result of tool '{$event->name}': {$exception->getMessage()}");

            try {
                $sent = $this->sessions->events()->send($this->sessionId, ['events' => [$result]]);
            } catch (ErrorException $exception) {
                if ($this->isGoneAfter($exception)) {
                    return new SessionToolCall($event, SessionToolCall::CLOSED, $result);
                }

                $sent = null;
                $this->refused[$id] = true;
            }
        }

        unset($this->unsent[$id]);
        // what refused both can be something else than the result, and be gone by the next run, which sends it once more
        $this->record->put($id, $sent === null ? ['state' => 'refused', 'result' => $refused] : ['state' => 'sent']);

        return new SessionToolCall($event, match (true) {
            $sent === null => SessionToolCall::REFUSED,
            // a call that has its result already takes no other
            $sent->data === [] => SessionToolCall::CLOSED,
            default => SessionToolCall::ANSWERED,
        }, $result);
    }

    /**
     * Sends a decision, and returns the event, or null when the API didn't take it: the call was closed or decided meanwhile, or
     * can't be read yet, which another look tells.
     *
     * @return array<string, mixed>|null
     */
    private function sendDecision(string $id, bool|string $decision): ?array
    {
        $event = ['type' => 'user.tool_confirmation', 'tool_use_id' => $id, 'result' => $decision === true ? 'allow' : 'deny', ...(is_string($decision) && $decision !== '' ? ['deny_message' => self::reason($decision)] : [])];

        try {
            $this->sessions->events()->send($this->sessionId, ['events' => [$event]]);
        } catch (ErrorException $exception) {
            $this->isGoneAfter($exception);

            return null;
        }

        $this->confirmed[$id] = true;

        return $event;
    }

    /**
     * Whether the API didn't take what was sent because the session was deleted, rather than for what it is; anything else is
     * thrown.
     */
    private function isGoneAfter(ErrorException $exception): bool
    {
        if (! in_array($exception->getStatusCode(), [400, 404, 413], true)) {
            throw $exception;
        }

        return $this->isGone = $exception->getStatusCode() === 404;
    }

    private function isGone(): bool
    {
        return $this->isGone;
    }

    private function decide(SessionEvent $event): bool|string|null
    {
        $confirm = $this->confirm;

        return $confirm === null ? null : $this->called(fn (): bool|string|null => $confirm($event, $this->sessionId));
    }

    /**
     * Runs code of the caller's, and remembers what it throws: a lost connection of its own isn't one to go on after.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function called(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            throw $this->thrown = $exception;
        }
    }

    /**
     * The seconds to wait after a failure, or null for one that ends the run.
     *
     * @internal for the Laravel package's queued runner
     */
    public function waitAfter(Throwable $exception): ?int
    {
        if ($exception === $this->thrown) {
            return null;
        }

        // an answer that broke off partway, or a proxy's page; before the first good one, it can be a request that can't be sent
        if ($this->wasRead && ($exception instanceof TransporterException || $exception instanceof UnserializableResponse)) {
            return 0;
        }

        return SessionFailure::wait($exception);
    }

    /**
     * A reason to deny as the API takes it: UTF-8, and at most 10,000 characters.
     */
    private static function reason(string $text): string
    {
        $text = ToolOutput::utf8($text);

        return preg_match('/^.{0,10000}/us', $text, $match) === 1 ? $match[0] : $text;
    }

    private function owns(SessionEvent $event): bool
    {
        return $event->type === 'agent.custom_tool_use' && isset($this->tools[$event->name ?? '']);
    }

    private function eventOf(SessionCall $call): SessionEvent
    {
        return $call->event ?? throw new LogicException('A call without its event waits for nobody.');
    }
}
