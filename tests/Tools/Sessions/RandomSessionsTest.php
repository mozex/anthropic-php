<?php

declare(strict_types=1);

use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Tools\Sessions\CallsInMemory;
use Anthropic\Tools\Tool;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * One random session, played by a server, people and one or two runners that share a record and can crash at any request or in
 * the middle of a tool. Every request, pause and tool is a point where any of them can go next.
 */
class RandomSession
{
    private Randomizer $random;

    public FakeSession $session;

    private CallsInMemory $record;

    /** @var list<string> what went wrong */
    public array $problems = [];

    /** @var array<string, int> how often each call's tool ran */
    public array $ran = [];

    /** @var array<int, Fiber<mixed, mixed, void, string>> */
    private array $runners = [];

    /** @var array<int, FakeSession> the session as each runner last read it */
    private array $read = [];

    /** @var list<string> */
    public array $trail = [];

    public int $crashes = 0;

    private int $ids = 0;

    private int $sleeps = 0;

    private int $current = 0;

    private bool $draining = false;

    /** @var array<string, bool|null> what the runners' confirm says of each call */
    private array $decisions = [];

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Xoshiro256StarStar($seed));
        $this->session = new FakeSession(
            asyncTools: $this->chance(40),
            listsPending: $this->chance(85),
            logsResults: $this->chance(80),
            customPermissions: $this->chance(80),
            pageSize: $this->pick([25, 1000]),
        );
        $this->record = new CallsInMemory;
        $this->session->between = function (string $point): void {
            if ($point === 'after list') {
                $this->read[$this->current] = clone $this->session;
            }

            if ($point === 'sleep' && ++$this->sleeps > 2) {
                // a server doesn't leave what it can do for long
                $this->sleeps = 0;
                $this->session->progress();
            }

            Fiber::getCurrent() === null || Fiber::suspend();
        };
    }

    public function play(): self
    {
        $this->session->message();
        $confirms = $this->chance(50);

        for ($step = 0; $step < 6_000; $step++) {
            $this->draining = $step > 250;

            if ($this->runners === []) {
                if ($this->draining && ! $this->goOn()) {
                    return $this->judge();
                }

                $this->start($confirms);
                $this->chance(30) && $this->start($confirms);
            }

            if ($this->chance($this->draining ? 25 : 45)) {
                $this->draining ? $this->session->progress() : $this->act();
            } else {
                $this->resume($this->pick(array_keys($this->runners)));
            }
        }

        $this->problems[] = 'the runners never ended';

        return $this;
    }

    private function start(bool $confirms): void
    {
        $tool = Tool::make('lookup', function (string $id): string {
            $call = $this->session->calls[$id];
            $this->ran[$id] = ($this->ran[$id] ?? 0) + 1;
            $this->trail[] = "ran {$id}";

            // it starts right after a look, so one the history showed closed isn't run, however long a person took before
            if (array_filter(($this->read[$this->current] ?? $this->session)->log, fn (array $event): bool => str_ends_with($event['type'], 'tool_result') && in_array($id, [$event['custom_tool_use_id'] ?? null, $event['tool_use_id'] ?? null], true)) !== []) {
                $this->problems[] = "{$id} ran though it was closed";
            }

            // the first decision of those it could read
            $read = $this->read[$this->current] ?? $this->session;
            $decisions = array_column(array_filter([...$read->log, ...$read->pending], fn (array $event): bool => $event['type'] === 'user.tool_confirmation' && $event['tool_use_id'] === $id), 'result');

            if ($call['permission'] === 'deny' || ($call['permission'] !== 'allow' && ($decisions[0] ?? null) !== 'allow')) {
                $this->problems[] = "{$id} ran without a permission";
            }

            $this->session->now += $this->pick([0, 1, 40, 300]);
            Fiber::suspend();

            return "ran {$id}";
        }, 'Looks something up.');
        $confirm = ! $confirms ? null : function (SessionEvent $call): ?bool {
            // a person takes their time
            $this->session->now += $this->pick([0, 0, 30]);
            Fiber::suspend();

            return $this->decisions[$call->id ?? ''] ??= $this->pick([true, true, false, null]);
        };
        $runner = fakeSessionRunner($this->session, [$tool], $confirm, $this->record, lostAfter: 400);
        $this->runners[] = new Fiber(fn (): string => $runner->runUntilDone());
    }

    private function resume(int $id): void
    {
        $fiber = $this->runners[$id];

        if ($fiber->isStarted() && ! $this->draining && $this->random->getInt(1, 150) === 1) {
            $this->crashes++;
            $this->trail[] = 'crash';
            unset($this->runners[$id], $fiber);
            gc_collect_cycles();

            return;
        }

        $this->current = $id;
        $fiber->isStarted() ? $fiber->resume() : $fiber->start();

        if ($fiber->isTerminated()) {
            unset($this->runners[$id]);
            $this->trail[] = 'ended '.$fiber->getReturn();
            $this->ended($fiber->getReturn(), $this->read[$id] ?? $this->session);
        }
    }

    /**
     * Whether a run that ended had reason to, given what it last read.
     */
    private function ended(string $endedBy, FakeSession $session): void
    {
        if ($endedBy === 'terminated') {
            $session->state === 'live' && $this->problems[] = 'ended with a session that is live';

            return;
        }

        $session->status() === 'idle' || $this->problems[] = 'ended while the session worked';

        foreach (array_keys($session->calls) as $id) {
            if ($this->canAnswer($session, $id) && ! isset($this->ran[$id])) {
                $this->problems[] = "ended with {$id} to answer";
            }
        }

        // nobody can know of what others sent when the history doesn't show it
        if (! $session->listsPending) {
            return;
        }

        $later = clone $session;
        $later->between = null;

        try {
            while (true) {
                $later->takeInput();
            }
        } catch (DisabledAction) {
            // a thread that still waits for someone else goes nowhere
            $later->status() === 'idle' || $this->problems[] = 'ended before the session took its input';
        }
    }

    /**
     * Whether a runner should run this call: one of its tool's, allowed, that the session waits for and that no earlier one of its
     * thread holds back.
     */
    private function canAnswer(FakeSession $session, string $id): bool
    {
        $call = $session->calls[$id];
        $isAllowed = fn (array $call): bool => $call['permission'] === 'allow' || $call['confirmed'];

        if ($call['type'] !== 'agent.custom_tool_use' || $call['name'] !== 'lookup' || ! $isAllowed($call) || ! $session->waitsFor($id)) {
            return false;
        }

        // the scripts of a thread that failed end when it runs again, and their calls with them
        if ($session->asyncTools && $session->threads[$call['thread']]['status'] === 'retries_exhausted') {
            return false;
        }

        foreach ($session->asyncTools ? [] : $session->threads[$call['thread']]['batch'] as $earlier) {
            if ($earlier === $id) {
                break;
            }

            if ($session->calls[$earlier]['name'] === 'lookup' && $session->calls[$earlier]['type'] === 'agent.custom_tool_use' && ! $isAllowed($session->calls[$earlier])) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a person or the app does with a session no runner is at: false when it's through.
     */
    private function goOn(): bool
    {
        if ($this->session->progress()) {
            return true;
        }

        foreach ($this->session->calls as $id => $call) {
            if (! $this->session->waitsFor($id) || isset($this->ran[$id])) {
                continue;
            }

            try {
                if ($call['permission'] !== 'allow' && $call['confirmations'] === []) {
                    $this->session->confirm($id, $this->pick(['allow', 'deny']));

                    return true;
                }

                if ($call['name'] === 'other') {
                    $this->session->answer($id);

                    return true;
                }
            } catch (DisabledAction) {
                // not one a client can do something about now
            }
        }

        return false;
    }

    private function act(): void
    {
        $thread = $this->chance(6) ? FakeSession::GRADER : $this->pick([FakeSession::PRIMARY, FakeSession::PRIMARY, FakeSession::CHILD]);
        $actions = [
            fn () => $this->ids > 12 ? throw new DisabledAction : $this->session->startTurn($thread),
            fn () => $this->calls($thread),
            fn () => $this->calls($thread),
            fn () => $this->session->requireAction($thread),
            fn () => $this->session->takeInput($thread),
            fn () => $this->session->takeInput($thread),
            fn () => $this->session->serverResult($thread),
            fn () => $this->session->resume($thread),
            fn () => $this->chance(30) ? $this->session->endTurn($thread) : throw new DisabledAction,
            fn () => $this->person(),
            ...($this->chance(8) ? [
                fn () => $this->session->earlyEndTurn(),
                fn () => $this->session->reschedule($thread),
                fn () => $this->session->closeCall($this->pick(array_keys($this->session->calls) ?: [''])),
                fn () => $this->chance(20) ? $this->session->interrupt() : throw new DisabledAction,
                fn () => $this->chance(20) ? $this->session->terminateThread() : throw new DisabledAction,
                fn () => $this->chance(20) ? $this->session->exhaustRetries($thread) : throw new DisabledAction,
                fn () => $this->chance(20) ? $this->session->goOnWithoutResults($thread) : throw new DisabledAction,
                fn () => $this->chance(5) ? $this->session->archive() : throw new DisabledAction,
            ] : []),
        ];

        foreach ($this->random->shuffleArray($actions) as $action) {
            try {
                $action();

                return;
            } catch (DisabledAction) {
                // another one
            }
        }
    }

    private function person(): void
    {
        $id = $this->pick(array_keys($this->session->calls) ?: ['']);
        $call = $this->session->calls[$id] ?? throw new DisabledAction;

        if (! $this->session->waitsFor($id)) {
            throw new DisabledAction;
        }

        $call['permission'] === 'allow' || $call['confirmed']
            ? ($call['name'] === 'other' && $call['type'] === 'agent.custom_tool_use' ? $this->session->answer($id) : throw new DisabledAction)
            : $this->session->confirm($id, $this->pick(['allow', 'allow', 'deny']));
    }

    private function calls(string $thread): void
    {
        if ($this->ids > 15) {
            throw new DisabledAction;
        }

        $calls = [];

        for ($i = $this->random->getInt(1, 3); $i > 0; $i--) {
            $isCustom = $thread !== FakeSession::GRADER && $this->chance(75);
            $calls[] = ['call_'.$this->ids++, $isCustom ? $this->pick(['lookup', 'lookup', 'lookup', 'other']) : 'lookup', [
                'type' => $isCustom ? 'agent.custom_tool_use' : $this->pick(['agent.tool_use', 'agent.mcp_tool_use']),
                // the permission of a call that shows none is `allow`
                'permission' => $isCustom && ! $this->session->customPermissions ? 'allow' : $this->pick(['allow', 'allow', 'allow', 'ask', 'deny']),
            ]];
        }

        $this->session->call($thread, ...$calls);
    }

    private function judge(): self
    {
        foreach ($this->session->calls as $id => $call) {
            $times = $this->ran[$id] ?? 0;
            $times > 1 && $this->problems[] = "{$id} ran {$times} times";
            count($call['results']) > 1 && $this->problems[] = "{$id} was answered twice";

            if ($this->canAnswer($this->session, $id)) {
                $this->problems[] = "{$id} was never answered";
            }
        }

        return $this;
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param  non-empty-list<T>  $from
     * @return T
     */
    private function pick(array $from): mixed
    {
        return $from[$this->random->getInt(0, count($from) - 1)];
    }
}

// SESSION_SEEDS=5000 plays more of them, from SESSION_SEED on, after a change to the runner or its rules
test('whatever a session, its people and its runners do, each allowed call is answered, and none runs twice', function () {
    $from = (int) (getenv('SESSION_SEED') ?: 1);
    $problems = [];
    $ran = $crashes = 0;

    for ($seed = $from; $seed < $from + (int) (getenv('SESSION_SEEDS') ?: 150); $seed++) {
        $played = (new RandomSession($seed))->play();
        $ran += count($played->ran);
        $crashes += $played->crashes;

        if ($played->problems !== []) {
            $problems[$seed] = $played->problems[0];
        }
    }

    expect($problems)->toBe([])
        // it did play something
        ->and($ran)->toBeGreaterThan(100)
        ->and($crashes)->toBeGreaterThan(10);
});
