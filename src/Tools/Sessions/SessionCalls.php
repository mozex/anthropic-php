<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Responses\Sessions\SessionEvent;
use Closure;

/**
 * Which tool calls a session waits for, and whether it goes on by itself, read from its events alone, the oldest first. The
 * rules for the calls are those of the official TypeScript SDK's session tool runner (v1.25.0).
 *
 * @internal
 */
class SessionCalls
{
    /**
     * The events that tell; the others of a history can stay where they are.
     */
    public const TYPES = [
        'agent.tool_use',
        'agent.mcp_tool_use',
        'agent.custom_tool_use',
        'agent.tool_result',
        'agent.mcp_tool_result',
        'user.tool_result',
        'user.custom_tool_result',
        'user.tool_confirmation',
        'user.message',
        'user.define_outcome',
        'session.status_idle',
        'session.status_running',
        'session.status_rescheduled',
        'session.status_terminated',
        'session.thread_status_running',
        'session.thread_status_rescheduled',
        'session.thread_status_idle',
        'session.thread_status_terminated',
        'workflow_run.created',
        'workflow_run.status_running',
        'workflow_run.status_idle',
        'workflow_run.status_ended',
    ];

    /**
     * Whether the session is over.
     */
    public bool $ended = false;

    /**
     * @var array<string, true> the events read, by ID
     */
    private array $seen = [];

    /**
     * @var array<string, SessionCall> the calls without a result, in the order they were made
     */
    private array $calls = [];

    /**
     * @var array<string, string> the calls with a result, and the thread of each; an empty one is the primary
     */
    private array $closed = [];

    /**
     * The newest status event, when it's an idle: its reason, the calls it lists, and whether an answer, or something that
     * starts a turn, came after it.
     *
     * @var array{reason: string|null, listed: list<string>, answered: bool, started: bool}|null
     */
    private ?array $idle = null;

    /**
     * @var array<string, array{status: string, reason: string|null}> each thread's newest status
     */
    private array $threads = [];

    /**
     * The primary thread, the only one there is at the first status of any.
     */
    private ?string $primary = null;

    /**
     * The thread whose status changed last.
     */
    private ?string $lastThread = null;

    /**
     * @var array<string, bool> the workflow runs that haven't ended, and whether each is at work rather than paused
     */
    private array $runs = [];

    /**
     * @param  bool  $asyncTools  whether the agent goes on while its calls are open
     */
    public function __construct(private readonly bool $asyncTools = false) {}

    public function add(SessionEvent $event): void
    {
        $id = $event->id ?? '';

        if (isset($this->seen[$id])) {
            return;
        }

        $this->seen[$id] = true;

        match ($event->type) {
            'agent.tool_use', 'agent.mcp_tool_use', 'agent.custom_tool_use' => $this->called($id, $event),
            'agent.tool_result', 'user.tool_result' => $this->answered($event->toolUseId),
            'agent.mcp_tool_result' => $this->answered($event->mcpToolUseId),
            'user.custom_tool_result' => $this->answered($event->customToolUseId),
            'user.tool_confirmation' => $this->confirmed($event->toolUseId, $event->result === 'allow'),
            'user.message', 'user.define_outcome' => $this->started(),
            'session.status_idle' => $this->wentIdle($event->stopReason, $event->callsToAnswer()),
            'session.status_running', 'session.status_rescheduled' => $this->idle = null,
            'session.status_terminated', 'session.deleted' => $this->ended = true,
            'session.thread_status_running', 'session.thread_status_rescheduled' => $this->threadIs($event, 'running'),
            'session.thread_status_idle' => $this->threadIs($event, 'idle'),
            'session.thread_status_terminated' => $this->threadIs($event, 'terminated'),
            'workflow_run.created', 'workflow_run.status_running' => $this->runs[$event->workflowRunId ?? ''] = true,
            'workflow_run.status_idle' => $this->runs[$event->workflowRunId ?? ''] = false,
            'workflow_run.status_ended' => $this->runEnded($event->workflowRunId ?? ''),
            default => null,
        };
    }

    public function has(?string $eventId): bool
    {
        return $eventId !== null && isset($this->seen[$eventId]);
    }

    /**
     * What tells this history from a longer one.
     */
    public function mark(): string
    {
        return count($this->seen).' '.(array_key_last($this->seen) ?? '');
    }

    /**
     * The calls that wait for a client, the oldest first: for a result, or for a decision on one the server runs.
     *
     * @return array<string, SessionCall>
     */
    public function open(): array
    {
        return array_filter($this->calls, fn (SessionCall $call): bool => $this->isOpen($call) && ($call->isCustom() || $call->needsConfirmation()));
    }

    /**
     * Why the session went idle; null when its newest status isn't an idle.
     */
    public function stopReason(): ?string
    {
        return $this->idle['reason'] ?? null;
    }

    /**
     * Whether an earlier call of the same thread comes first: one of the runner's own that isn't confirmed yet, or that another
     * run has started. With async tools a thread's calls go in any order.
     *
     * @param  Closure(SessionEvent): bool  $owns
     * @param  array<string, true>  $taken
     */
    public function isBehind(string $id, Closure $owns, array $taken): bool
    {
        $call = $this->calls[$id];

        // a thread that sends no status events never shows that the earlier call stopped waiting
        if ($this->asyncTools || ($call->thread() !== null && ! isset($this->threads[$call->thread()]))) {
            return false;
        }

        foreach ($this->calls as $earlierId => $earlier) {
            if ($earlier === $call) {
                return false;
            }

            // the earlier call may never get a result, so an idle that lists only the later one ends the wait
            if ($earlier->event !== null && $earlier->thread() === $call->thread() && $earlier->listedAt >= $call->listedAt && ! $earlier->isDenied() && $owns($earlier->event)
                && ($earlier->sessionWaits === null || ($earlier->isWaitedOn() && ($earlier->needsConfirmation() || isset($taken[$earlierId]))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an idle session is about to go on though no status says so yet: it got something to work on, or an answer that
     * the idle still lists, or a subagent does something the primary thread will hear of.
     *
     * @param  array<string, true>  $answered  the calls answered by a runner, which the history may not show yet
     * @param  array<string, true>  $confirmed  the calls it confirmed, the same way
     */
    public function goesOn(array $answered, array $confirmed): bool
    {
        // a session nobody sent anything yet
        if ($this->seen === []) {
            return false;
        }

        if ($this->idle === null || $this->idle['started']) {
            return true;
        }

        foreach (array_intersect_key($this->calls, $confirmed) as $call) {
            if ($call->confirmation === null) {
                return true;
            }
        }

        foreach (array_intersect_key($this->calls, $answered) as $id => $call) {
            if ($this->isOpen($call) && ! in_array($id, $this->idle['listed'], true)) {
                return true;
            }
        }

        return $this->idle['reason'] === 'requires_action'
            ? $this->listedAreAnswered($this->idle['listed'], $answered) || $this->subagentEnded()
            : $this->idle['answered'] || $this->subagentEnded() || $this->subagentWorks();
    }

    /**
     * Whether a workflow run is at work though the agent's own turn failed: its threads can call a tool for as long as it runs.
     */
    public function hasRunAtWork(): bool
    {
        return $this->stopReason() === 'retries_exhausted' && in_array(true, $this->runs, true);
    }

    private function called(string $id, SessionEvent $event): void
    {
        $call = $this->calls[$id] ?? new SessionCall;
        $call->event = $event;

        // a result can be listed before its call
        if (isset($this->closed[$id])) {
            $this->closed[$id] = (string) $event->sessionThreadId;

            return;
        }

        // at the end, so that the calls stay in the order they were made
        unset($this->calls[$id]);
        $this->calls[$id] = $call;

        // without a permission, only an idle that lists the call shows that the server didn't refuse it; a subagent's comes here
        // only when it needs a client
        if ($event->sessionThreadId !== null || $event->evaluatedPermission !== null) {
            $call->sessionWaits = true;
        }
    }

    private function answered(?string $id): void
    {
        if ($id === null) {
            return;
        }

        $this->closed[$id] ??= (string) ($this->calls[$id] ?? null)?->thread();
        unset($this->calls[$id]);
        $this->afterIdle('answered');
    }

    private function confirmed(?string $id, bool $allowed): void
    {
        foreach ($this->among($id === null ? [] : [$id]) as $call) {
            $call->confirmation ??= $allowed ? 'allow' : 'deny';

            // one of a client's own tools still waits for its result
            if (! $allowed || ! $call->isCustom()) {
                $this->afterIdle('answered');
            }
        }
    }

    private function started(): void
    {
        $this->afterIdle('started');
    }

    /**
     * @param  'answered'|'started'  $what
     */
    private function afterIdle(string $what): void
    {
        if ($this->idle !== null) {
            $this->idle[$what] = true;
        }
    }

    private function runEnded(string $run): void
    {
        unset($this->runs[$run]);
        // the agent reads the run's result in a turn of its own
        $this->started();
    }

    /**
     * @param  list<string>  $listed
     */
    private function wentIdle(?string $reason, array $listed): void
    {
        $this->idle = ['reason' => $reason, 'listed' => $listed, 'answered' => false, 'started' => false];

        if ($reason === 'requires_action') {
            $this->list($listed);

            return;
        }

        foreach ($this->calls as $call) {
            // after this one alone, the session still takes the results it was waiting for
            $call->sessionWaits = $reason === 'retries_exhausted' && $call->sessionWaits === true;
        }
    }

    private function threadIs(SessionEvent $event, string $status): void
    {
        $thread = $event->sessionThreadId ?? '';
        $this->primary ??= $thread;
        $this->lastThread = $thread;
        $this->threads[$thread] = ['status' => $status, 'reason' => $event->stopReason];

        if ($status === 'running') {
            return;
        }

        $stop = $status === 'terminated' ? $status : $event->stopReason ?? $status;

        foreach ($this->calls as $call) {
            // with async tools, the scripts of a thread that failed end when it runs again, their calls with them
            if ($call->event !== null && ($call->thread() === $thread || ($this->asyncTools && $stop === 'retries_exhausted' && $call->thread() === null && $thread === $this->primary))) {
                $call->threadStop = $stop;
            }
        }

        foreach ($stop === 'requires_action' ? $this->list($event->callsToAnswer()) : [] as $call) {
            $call->threadStop = null;
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<SessionCall>
     */
    private function list(array $ids): array
    {
        $calls = $this->among($ids);

        foreach ($calls as $call) {
            $call->sessionWaits = true;
            $call->listedAt = count($this->seen);
        }

        return $calls;
    }

    /**
     * The calls of these IDs. One that wasn't read yet can be that of a later event, and one that was, but isn't a call's, isn't.
     *
     * @param  list<string>  $ids
     * @return list<SessionCall>
     */
    private function among(array $ids): array
    {
        $calls = [];

        foreach ($ids as $id) {
            if (! isset($this->calls[$id]) && ! isset($this->seen[$id]) && ! isset($this->closed[$id])) {
                $this->calls[$id] = new SessionCall;
            }

            if (isset($this->calls[$id])) {
                $calls[] = $this->calls[$id];
            }
        }

        return $calls;
    }

    private function isOpen(SessionCall $call): bool
    {
        return $call->event !== null && $call->isWaitedOn() && ! $call->isDenied() && ($this->threads[$call->thread() ?? '']['status'] ?? null) !== 'terminated';
    }

    /**
     * Whether the answers to the calls an idle lists let a thread go on: all of its own, or any with async tools. A listed call
     * that can't be read yet says that the history has more to come.
     *
     * @param  list<string>  $listed
     * @param  array<string, true>  $answered
     */
    private function listedAreAnswered(array $listed, array $answered): bool
    {
        $waiting = $done = [];

        foreach ($listed as $id) {
            $call = $this->calls[$id] ?? null;

            if ($call === null && ! isset($this->closed[$id])) {
                // the ID of something that isn't a call
                continue;
            }

            if ($call !== null && $call->event === null) {
                return true;
            }

            $isDone = $call === null || isset($answered[$id]) || $call->isDenied() || (! $call->isCustom() && ! $call->needsConfirmation());
            $thread = $call === null ? $this->closed[$id] : (string) $call->thread();
            $isDone ? $done[] = $thread : $waiting[] = $thread;
        }

        return $this->asyncTools ? $done !== [] : array_diff($done, $waiting) !== [];
    }

    /**
     * Whether the last thing that happened is that a subagent's turn ended: the primary thread gets its report.
     */
    private function subagentEnded(): bool
    {
        $last = $this->threads[$this->lastThread ?? ''] ?? null;

        return $last !== null && $this->lastThread !== $this->primary && ($last['status'] === 'terminated' || ($last['status'] === 'idle' && $last['reason'] !== 'requires_action'));
    }

    /**
     * Whether a subagent works, or its newest idle lists calls, though the session's status says that the turn ended: it's
     * corrected soon after, or the subagent takes an answer it got. One that failed still takes the results it waited for,
     * but with async tools.
     */
    private function subagentWorks(): bool
    {
        foreach ($this->threads as $thread => $status) {
            if ((string) $thread === $this->primary) {
                continue;
            }

            if ($status['status'] === 'running' || $status['reason'] === 'requires_action') {
                return true;
            }

            $left = array_filter($this->calls, fn (SessionCall $call): bool => $call->thread() === (string) $thread && ! $call->isDenied());

            if (! $this->asyncTools && $status['reason'] === 'retries_exhausted' && $left !== []) {
                return true;
            }
        }

        return false;
    }
}
