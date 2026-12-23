<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Contracts\ToolContract;
use Anthropic\Tools\Sessions\SessionToolRunner;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A runner over a fake session, on its clock.
 *
 * @param  list<ToolContract>  $tools
 */
function fakeSessionRunner(FakeSession $session, array $tools = [], mixed ...$options): SessionToolRunner
{
    $runner = new class($session->client()->sessions(), 'sesn_1', $tools, ...$options, sleep: $session->sleep(...)) extends SessionToolRunner
    {
        public ?FakeSession $clock = null;

        protected function now(): int
        {
            return $this->clock->now ?? parent::now();
        }
    };
    $runner->clock = $session;

    return $runner;
}

/**
 * What a schedule asks of a session that can't do it now.
 */
class DisabledAction extends Exception {}

/**
 * A Sessions API with one session, which writes only the event sequences and answers the API can produce: the official
 * TypeScript SDK's `tests/lib/tools/fake-sessions-api.ts` (v1.25.0, MIT) without its streams, corrected where the live API
 * answers otherwise. The server's side is played by calling its methods; one that the session's state doesn't allow throws a
 * `DisabledAction`. Its clock moves only when a test, a tool or the runner's pause moves it.
 */
class FakeSession implements ClientInterface
{
    public const PRIMARY = 'sthr_primary';

    public const CHILD = 'sthr_child';

    /** A thread whose calls reach the session's log while its status events never do. */
    public const GRADER = 'sthr_grader';

    public int $now = 1_800_000_000;

    /** @var list<array<string, mixed>> */
    public array $log = [];

    /** @var list<array<string, mixed>> what was sent and no thread took yet */
    public array $pending = [];

    /** @var array<string, array{id: string, name: string, thread: string, type: string, permission: string, shown: ?string, byServer: bool, resolved: bool, confirmed: bool, confirmations: list<string>, results: list<array<string, mixed>>}> */
    public array $calls = [];

    /** @var array<string, array{status: string, batch: list<string>, stopReason: string}> */
    public array $threads;

    public string $state = 'live';

    /** @var list<array{string, int|string, list<array<string, mixed>>}> each request: its kind, the status it got and the events it sent */
    public array $requests = [];

    /** @var list<int> the seconds of each pause */
    public array $pauses = [];

    /** @var list<Closure(self): mixed> what the server does, one at each pause of the runner */
    public array $steps = [];

    /** @var (Closure(string): void)|null called before each request is answered, and before its answer goes back */
    public ?Closure $between = null;

    public ?string $retrievedStatus = null;

    /** @var list<string> the IDs of events that can't be read yet */
    public array $hidden = [];

    private int $ids = 0;

    private ?string $sessionStatus = null;

    /** @var array<string, list<array{int|string|null, bool}>> */
    private array $faults = ['get' => [], 'list' => [], 'send' => []];

    /**
     * @param  bool  $listsPending  whether the history shows what was sent and no thread took yet, as the live API's does
     * @param  bool  $logsResults  whether a result is in the history as soon as it's sent, before its thread took it, as the live
     *                             API's is; the SDK's fake has it wait
     * @param  bool  $asyncTools  a thread but the grader makes calls and takes input while others are open, and goes idle only once the
     *                            server has nothing left to do
     */
    public function __construct(
        public bool $asyncTools = false,
        public bool $listsPending = true,
        public bool $logsResults = true,
        public bool $customPermissions = true,
        public int $pageSize = 1000,
    ) {
        $new = ['status' => 'new', 'batch' => [], 'stopReason' => 'end_turn'];
        $this->threads = [self::PRIMARY => $new, self::CHILD => $new, self::GRADER => $new];
    }

    public function client(): Client
    {
        return Anthropic::factory()->withApiKey('foo')->withMaxRetries(0)->withHttpClient($this)->make();
    }

    /**
     * The runner's pause: it only moves the clock, and the server takes its next step.
     */
    public function sleep(int $seconds): void
    {
        $this->pauses[] = $seconds;
        $this->now += $seconds;
        $step = array_shift($this->steps);
        $step === null || $step($this);
        $this->between === null || ($this->between)('sleep');
    }

    // What the server does

    public function startTurn(string $thread = self::PRIMARY): void
    {
        $this->require(in_array($this->threads[$thread]['status'], ['new', 'turn_ended', 'retries_exhausted'], true) && $this->threads[$thread]['batch'] === []);
        $this->require($this->canAct($thread));
        $this->require($thread === self::PRIMARY || $this->threads[self::PRIMARY]['status'] === 'running');
        $this->require($thread === self::PRIMARY || $this->threads[self::PRIMARY]['batch'] === [] || $this->isAsync($thread));

        if ($thread === self::CHILD && $this->threads[$thread]['status'] === 'new') {
            $this->append($this->event('session.thread_created', ['session_thread_id' => $thread, 'agent_name' => 'child']));
        }

        $this->setStatus($thread, 'running');

        if ($thread === self::PRIMARY) {
            if (array_filter($this->pending, fn (array $row): bool => $row['type'] === 'user.message') === []) {
                $this->message();
            }

            $this->moveToLog(fn (array $row): bool => $row['type'] === 'user.message');
        }
    }

    /**
     * Calls of one response of a thread, each `[id, name, fields]`: `permission` (`allow`), `type` (`agent.custom_tool_use`).
     *
     * @param  array{0: string, 1?: string, 2?: array<string, mixed>}  ...$calls
     */
    public function call(string $thread, array ...$calls): void
    {
        $this->require($this->threads[$thread]['status'] === 'running' && ($this->threads[$thread]['batch'] === [] || $this->isAsync($thread)) && $this->canAct($thread));
        $events = [];

        foreach ($calls as $call) {
            [$id, $name, $fields] = $call + [1 => 'lookup', 2 => []];
            $type = $fields['type'] ?? 'agent.custom_tool_use';
            $permission = $fields['permission'] ?? 'allow';
            $shown = $this->customPermissions || $type !== 'agent.custom_tool_use' ? $permission : null;
            $this->calls[$id] = ['id' => $id, 'name' => $name, 'thread' => $thread, 'type' => $type, 'permission' => $permission, 'shown' => $shown, 'byServer' => $type !== 'agent.custom_tool_use', 'resolved' => false, 'confirmed' => false, 'confirmations' => [], 'results' => []];
            $this->threads[$thread]['batch'][] = $id;

            // the server shows the primary thread only the calls of a subagent that wait for a client
            if ($thread === self::PRIMARY || in_array($id, $this->blockedOn($thread), true)) {
                $events[] = [...$this->event($type), 'id' => $id, 'name' => $name, 'input' => $fields['input'] ?? ['id' => $id], ...($shown === null ? [] : ['evaluated_permission' => $shown]), ...($type === 'agent.mcp_tool_use' ? ['mcp_server_name' => 'server'] : []), ...($thread === self::PRIMARY ? [] : ['session_thread_id' => $thread])];
            }
        }

        $this->append(...$events);
    }

    public function requireAction(string $thread = self::PRIMARY): void
    {
        $this->require(in_array($this->threads[$thread]['status'], ['running', 'rescheduled', 'retries_exhausted'], true));
        $this->require($this->blockedOn($thread) !== [] && $this->canAct($thread));
        $this->require(! $this->isAsync($thread) || count($this->blockedOn($thread)) === count($this->threads[$thread]['batch']));
        $this->setStatus($thread, 'requires_action');
    }

    /**
     * The thread runs again, even though it may still need answers.
     */
    public function resume(string $thread = self::PRIMARY): void
    {
        $works = $this->isAsync($thread) || count($this->blockedOn($thread)) < count($this->threads[$thread]['batch']);
        $status = $this->threads[$thread]['status'];
        $this->require((($status === 'requires_action' && $works) || $status === 'rescheduled') && $this->canAct($thread));
        $this->setStatus($thread, 'running');
    }

    /**
     * The result of the first call the server runs itself, or denied.
     */
    public function serverResult(string $thread = self::PRIMARY): void
    {
        $id = array_values(array_diff($this->threads[$thread]['batch'], $this->blockedOn($thread)))[0] ?? null;
        $this->require($id !== null && $this->threads[$thread]['status'] === 'running' && $this->canAct($thread));
        $this->writeResult($id);
    }

    /**
     * The thread takes one input a client sent, which moves to the log under the same ID.
     */
    public function takeInput(string $thread = self::PRIMARY): void
    {
        $blocked = $this->blockedOn($thread);
        $status = $this->threads[$thread]['status'];
        $this->require($blocked !== [] && in_array($status, ['running', 'requires_action', 'retries_exhausted'], true) && $this->canAct($thread));
        $async = $this->isAsync($thread);
        $asks = fn (string $id): bool => ! in_array($this->calls[$id]['permission'], ['allow', 'deny'], true) && ! $this->calls[$id]['confirmed'];
        $row = null;

        foreach ($this->pending as $candidate) {
            $id = self::target($candidate);

            if (in_array($id, $blocked, true) && ($candidate['type'] === 'user.tool_confirmation') === $asks($async ? $id : $blocked[0]) && ($async || $id === $blocked[0] || $this->calls[$id]['permission'] === 'allow')) {
                $row = $candidate;

                break;
            }
        }

        $this->require($row !== null);

        if ($async && $status !== 'running') {
            $this->setStatus($thread, 'running');
        }

        $this->moveToLog(fn (array $candidate): bool => $candidate['id'] === $row['id']);
        $id = self::target($row);

        if ($row['type'] !== 'user.tool_confirmation') {
            $this->resolve($id);
        } elseif ($row['result'] === 'allow') {
            $this->calls[$id]['confirmed'] = true;
        } else {
            $this->writeResult($id);
        }

        if (! $async && ($status === 'retries_exhausted' || ($status !== 'running' && count($this->blockedOn($thread)) < count($blocked)))) {
            $this->setStatus($thread, $this->blockedOn($thread) !== [] ? 'requires_action' : 'running');
        }
    }

    /**
     * The script that made the call ends, or the server withdraws the call, while its thread goes on.
     */
    public function closeCall(string $id, string $type = 'user.custom_tool_result'): void
    {
        $thread = $this->calls[$id]['thread'] ?? '';
        $this->require($thread !== '' && $this->isAsync($thread) && in_array($id, $this->threads[$thread]['batch'], true));
        $this->require($this->threads[$thread]['status'] === 'running' && $this->canAct($thread));
        $this->writeResult($id, $type);
    }

    public function reschedule(string $thread = self::PRIMARY): void
    {
        $this->require(in_array($this->threads[$thread]['status'], ['running', 'requires_action'], true) && $thread !== self::GRADER && $this->canAct($thread));
        $this->setStatus($thread, 'rescheduled');
    }

    public function exhaustRetries(string $thread = self::PRIMARY): void
    {
        $this->require(in_array($this->threads[$thread]['status'], ['running', 'requires_action', 'rescheduled'], true) && $thread !== self::GRADER && $this->canAct($thread));
        $this->setStatus($thread, 'retries_exhausted');
    }

    /**
     * The thread goes on without the results it waited for, as at an error, which its next turn starts from.
     */
    public function goOnWithoutResults(string $thread = self::PRIMARY): void
    {
        $this->require($this->threads[$thread]['batch'] !== [] && in_array($this->threads[$thread]['status'], ['running', 'requires_action'], true) && $this->canAct($thread) && ! $this->isAsync($thread));

        foreach ($this->threads[$thread]['batch'] as $id) {
            $this->calls[$id]['resolved'] = true;
        }

        $this->threads[$thread]['batch'] = [];
        $this->setStatus($thread, 'running');
    }

    public function endTurn(string $thread = self::PRIMARY, string $stopReason = 'end_turn'): void
    {
        $this->require($this->threads[$thread]['status'] === 'running' && $this->threads[$thread]['batch'] === [] && $this->canAct($thread));
        $this->threads[$thread]['stopReason'] = $stopReason;
        $this->setStatus($thread, 'turn_ended');
    }

    /**
     * The session's status event says that the turn ended, though a subagent is at work or needs an answer.
     */
    public function earlyEndTurn(): void
    {
        $this->require($this->threads[self::PRIMARY]['status'] === 'turn_ended' && $this->state === 'live' && in_array($this->threads[self::CHILD]['status'], ['running', 'requires_action'], true));
        $this->sessionStatus = null;
        $this->append($this->statusEvent('session.status_', 'idle', 'end_turn'));
    }

    /**
     * Does the next thing a server would do without anybody's help; false when there's nothing.
     */
    public function progress(): bool
    {
        // an early end of the session's turn is corrected
        if ($this->sessionStatus === null && $this->log !== [] && $this->state === 'live' && $this->sessionEvents(self::PRIMARY) !== []) {
            $this->sessionStatus = null;
            $this->requireActionAgain();

            return true;
        }

        foreach ($this->threads as $thread => $is) {
            $hasWork = $is['status'] === 'rescheduled' || count($this->blockedOn($thread)) < count($is['batch']);

            foreach (['takeInput', 'serverResult', ...($hasWork ? ['resume'] : []), 'requireAction', 'endTurn'] as $action) {
                try {
                    $this->{$action}($thread);

                    return true;
                } catch (DisabledAction) {
                    // the next one
                }
            }
        }

        return false;
    }

    /**
     * The session's status, corrected after an early end of its turn.
     */
    public function requireActionAgain(): void
    {
        $this->require($this->state === 'live');
        $this->append(...$this->sessionEvents(self::PRIMARY));
    }

    public function interrupt(): void
    {
        $this->require($this->state === 'live' && $this->threads[self::PRIMARY]['status'] !== 'new');

        foreach ([self::GRADER, self::CHILD, self::PRIMARY] as $thread) {
            foreach ($this->threads[$thread]['batch'] as $id) {
                $sent = array_filter($this->pending, fn (array $row): bool => self::target($row) === $id && $row['type'] !== 'user.tool_confirmation');

                if ($sent !== []) {
                    $this->moveToLog(fn (array $row): bool => in_array($row, $sent, true));
                    $this->resolve($id);
                } else {
                    $this->writeResult($id, $this->asyncTools ? 'user.custom_tool_result' : 'agent.tool_result');
                }
            }
        }

        $this->moveToLog(fn (array $row): bool => $row['type'] === 'user.message');
        $this->append($this->event('user.interrupt'));

        foreach ([self::GRADER, self::CHILD, self::PRIMARY] as $thread) {
            if (! in_array($this->threads[$thread]['status'], ['new', 'turn_ended', 'terminated'], true)) {
                $this->threads[$thread]['stopReason'] = 'end_turn';
                $this->setStatus($thread, 'turn_ended', sessionToo: false);
            }
        }

        $this->append(...$this->sessionEvents(self::PRIMARY));
    }

    /**
     * The subagent's thread is archived or fails: no result is written, and the log may not show it.
     */
    public function terminateThread(bool $visible = true): void
    {
        $this->require($this->state === 'live' && ! in_array($this->threads[self::CHILD]['status'], ['new', 'terminated'], true));
        $this->threads[self::CHILD]['batch'] = [];
        $this->setStatus(self::CHILD, 'terminated', visible: $visible);
    }

    public function archive(): void
    {
        $this->require($this->state === 'live' && $this->status() === 'idle');
        $this->append($this->event('session.status_terminated'));
        $this->state = 'terminated';
    }

    public function delete(): void
    {
        $this->require($this->state !== 'deleted' && in_array($this->status(), ['idle', 'terminated'], true));
        $this->state = 'deleted';
    }

    public function emit(string $type, array $fields = []): void
    {
        $this->require($this->state === 'live');
        $this->append($this->event($type, $fields));
    }

    // What another client does

    /**
     * A message, listed as pending until a turn starts.
     */
    public function message(): void
    {
        $this->require($this->state === 'live');
        $this->accept(self::PRIMARY, ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'hi']]]);
    }

    public function confirm(string $id, string $result = 'allow'): void
    {
        $this->require(isset($this->calls[$id]) && $this->logged($id));
        $this->require($this->take(['type' => 'user.tool_confirmation', 'tool_use_id' => $id, 'result' => $result])[0] === 200);
    }

    public function answer(string $id): void
    {
        $this->require(isset($this->calls[$id]) && $this->logged($id));
        $this->require($this->take(['type' => 'user.custom_tool_result', 'custom_tool_use_id' => $id, 'content' => []])[1]['data'] !== []);
    }

    // Requests

    /**
     * The next requests of a kind (`get`, `list`, `send`) get this status, or no answer for `none`: one the server took all the same
     * when `$taken`. Null lets one through.
     */
    public function fail(string $kind, int|string|null $status, int $times = 1, bool $taken = false): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->faults[$kind][] = [$status, $taken];
        }
    }

    public function status(): string
    {
        $statuses = array_column($this->threads, 'status');

        return match (true) {
            $this->state !== 'live' => 'terminated',
            $this->retrievedStatus !== null => $this->retrievedStatus,
            in_array('running', $statuses, true) => 'running',
            in_array('rescheduled', $statuses, true) => 'rescheduling',
            default => 'idle',
        };
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $kind = match (true) {
            $request->getMethod() === 'POST' && str_ends_with($path, '/sesn_1/events') => 'send',
            str_ends_with($path, '/sesn_1/events') => 'list',
            str_ends_with($path, '/sesn_1') => 'get',
            default => throw new LogicException("No such endpoint: {$request->getMethod()} {$path}"),
        };
        $this->between === null || ($this->between)("before {$kind}");
        $events = $kind === 'send' ? json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['events'] : [];
        [$fault, $taken] = array_shift($this->faults[$kind]) ?? [null, false];
        [$status, $body] = $fault === null || $taken ? $this->respond($kind, $request, $events) : [0, []];
        $this->requests[] = [$kind, $fault ?? $status, $events];
        count($this->requests) < 20_000 || throw new LogicException('The runner asked 20,000 times.');
        $this->between === null || ($this->between)("after {$kind}");

        if ($fault === 'none') {
            throw new ConnectException('Connection reset', $request);
        }

        if ($fault === 'broken') {
            return new Response(200, ['Content-Type' => 'application/json'], '{"data": [');
        }

        [$status, $body] = $fault === null ? [$status, $body] : self::error((int) $fault, 'injected');

        return new Response($status, ['Content-Type' => 'application/json', ...($status === 429 ? ['retry-after' => '7'] : [])], (string) json_encode($body));
    }

    /**
     * How many times each kind of request was made.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return array_count_values(array_column($this->requests, 0));
    }

    /**
     * The events sent for a call, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function sentFor(string $id): array
    {
        return array_values(array_filter(array_merge(...array_column($this->requests, 2)), fn (array $event): bool => self::target($event) === $id));
    }

    /**
     * Whether the session still waits for this call's answer, and would take one.
     */
    public function waitsFor(string $id): bool
    {
        $call = $this->calls[$id];

        return $this->state === 'live' && ! $call['resolved'] && in_array($id, $this->blockedOn($call['thread']), true) && $this->threads[$call['thread']]['status'] !== 'terminated';
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{int, array<string, mixed>}
     */
    private function respond(string $kind, RequestInterface $request, array $events): array
    {
        if ($this->state === 'deleted') {
            return self::error(404, 'Session not found');
        }

        if ($kind === 'send') {
            return $this->take($events[0]);
        }

        if ($kind === 'get') {
            $session = json_decode(managedAgentsDocsExamples()['session'], true, flags: JSON_THROW_ON_ERROR);

            return [200, [...$session, 'id' => 'sesn_1', 'status' => $this->status(), 'async_tools' => ['type' => $this->asyncTools ? 'enabled' : 'disabled']]];
        }

        parse_str($request->getUri()->getQuery(), $query);
        $types = (array) ($query['types'] ?? []);
        $asked = fn (array $event): bool => ($types === [] || in_array($event['type'], $types, true)) && ! in_array($event['id'], $this->hidden, true);
        $log = array_values(array_filter($this->log, $asked));
        $start = (int) ($query['page'] ?? 0);
        $end = $start + min((int) ($query['limit'] ?? 20), $this->pageSize);
        $last = $end >= count($log);

        return [200, ['data' => [...array_slice($log, $start, $end - $start), ...($last && $this->listsPending ? array_values(array_filter($this->pending, fn (array $row): bool => $asked($row) && ! isset($row['logged']))) : [])], 'next_page' => $last ? null : (string) $end]];
    }

    /**
     * An event a client sends, as the live API takes it.
     *
     * @param  array<string, mixed>  $event
     * @return array{int, array<string, mixed>}
     */
    private function take(array $event): array
    {
        if ($this->state !== 'live') {
            return self::error(400, 'Cannot send events to archived session: sesn_1');
        }

        $id = self::target($event);
        $call = $this->calls[$id] ?? null;
        $asked = $call !== null && ! in_array($call['shown'], ['allow', 'deny', null], true);

        if ($event['type'] === 'user.tool_confirmation') {
            if (! $asked || $this->threads[$call['thread']]['status'] === 'terminated') {
                return self::error(400, "events.0.tool_use_id: tool use event `{$id}` was not found or did not ask for confirmation");
            }

            if (! $call['resolved']) {
                $this->calls[$id]['confirmations'][] = $event['result'];
            }

            return [200, ['data' => [$this->accept($call['thread'], $event)]]];
        }

        $content = $event['content'] ?? [];

        foreach ($content as $block) {
            if (($block['text'] ?? null) === '') {
                return self::error(400, 'events.0.content.0.text: value is required');
            }

            if (($event['is_error'] ?? false) === true && $block['type'] !== 'text') {
                return self::error(400, 'events.0.content: all content must be type `text` if `is_error` is true');
            }
        }

        if (strlen((string) json_encode($content)) > 20_000) {
            return self::error(413, 'Request is too large');
        }

        if ($call === null || $call['byServer'] || $event['type'] !== 'user.custom_tool_result' || $this->threads[$call['thread']]['status'] === 'terminated') {
            return self::error(400, "`custom_tool_use_id` \"{$id}\" does not match any custom_tool_use event in this session");
        }

        if ($call['resolved']) {
            return [200, ['data' => []]];
        }

        if ($call['permission'] !== 'allow' && ($call['confirmations'][0] ?? null) !== 'allow') {
            return self::error(400, "The call in `agent.custom_tool_use` event `{$id}` needs approval.");
        }

        $this->calls[$id]['resolved'] = true;
        $this->calls[$id]['results'][] = $event;

        return [200, ['data' => [$this->accept($call['thread'], $event)]]];
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private static function error(int $status, string $message): array
    {
        return [$status, ['type' => 'error', 'error' => ['type' => $status === 404 ? 'not_found_error' : 'invalid_request_error', 'message' => $message]]];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private static function target(array $event): string
    {
        return $event['tool_use_id'] ?? $event['custom_tool_use_id'] ?? $event['mcp_tool_use_id'] ?? '';
    }

    private function require(bool $condition): void
    {
        $condition || throw new DisabledAction;
    }

    private function isAsync(string $thread): bool
    {
        return $this->asyncTools && $thread !== self::GRADER;
    }

    private function canAct(string $thread): bool
    {
        // the primary thread waits while its work is graded
        return $this->state === 'live' && ! ($thread === self::PRIMARY && in_array($this->threads[self::GRADER]['status'], ['running', 'requires_action'], true));
    }

    private function logged(string $id): bool
    {
        return in_array($id, array_column($this->log, 'id'), true);
    }

    /**
     * The calls of a thread that need something of a client.
     *
     * @return list<string>
     */
    private function blockedOn(string $thread): array
    {
        return array_values(array_filter($this->threads[$thread]['batch'], function (string $id): bool {
            $call = $this->calls[$id];

            return $call['permission'] !== 'deny' && (! $call['byServer'] || ($call['permission'] !== 'allow' && ! $call['confirmed']));
        }));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function event(string $type, array $fields = []): array
    {
        return sessionEvent($type, 'sevt_'.$this->ids++, $fields);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function accept(string $thread, array $event): array
    {
        $row = [...$this->event($event['type'], $event), 'processed_at' => null, ...($thread === self::PRIMARY ? [] : ['session_thread_id' => $thread])];

        if ($this->logsResults && $event['type'] === 'user.custom_tool_result') {
            $row['processed_at'] = '2026-03-15T10:00:00Z';
            $this->append($row);
            $row['logged'] = true;
        }

        $this->pending[] = $row;

        return array_diff_key($row, ['logged' => true]);
    }

    /**
     * @param  Closure(array<string, mixed>): bool  $which
     */
    private function moveToLog(Closure $which): void
    {
        $taken = array_values(array_filter($this->pending, $which));
        $this->pending = array_values(array_filter($this->pending, fn (array $row): bool => ! $which($row)));
        $this->append(...array_map(fn (array $row): array => [...$row, 'processed_at' => '2026-03-15T10:00:00Z'], array_filter($taken, fn (array $row): bool => ! isset($row['logged']))));
    }

    private function resolve(string $id): void
    {
        $thread = $this->calls[$id]['thread'];
        $this->calls[$id]['resolved'] = true;
        $this->threads[$thread]['batch'] = array_values(array_diff($this->threads[$thread]['batch'], [$id]));
        $this->pending = array_values(array_filter($this->pending, fn (array $row): bool => self::target($row) !== $id));
    }

    /**
     * A result the server writes, which the log shows of a subagent's call only with async tools.
     */
    private function writeResult(string $id, ?string $type = null): void
    {
        $call = $this->calls[$id];
        $this->resolve($id);

        if ($call['thread'] !== self::PRIMARY && ! ($this->isAsync($call['thread']) && $this->logged($id))) {
            return;
        }

        $thread = $call['thread'] === self::PRIMARY ? [] : ['session_thread_id' => $call['thread']];
        $this->append(match (true) {
            $call['type'] === 'agent.mcp_tool_use' => $this->event('agent.mcp_tool_result', ['mcp_tool_use_id' => $id, ...$thread]),
            $call['type'] === 'agent.custom_tool_use' && ($type ?? 'user.custom_tool_result') === 'user.custom_tool_result' => $this->event('user.custom_tool_result', ['custom_tool_use_id' => $id, ...$thread]),
            default => $this->event('agent.tool_result', ['tool_use_id' => $id, ...$thread]),
        });
    }

    private function setStatus(string $thread, string $status, bool $visible = true, bool $sessionToo = true): void
    {
        $this->threads[$thread]['status'] = $status;
        $events = [];

        if ($visible && $thread !== self::GRADER && ($status !== 'rescheduled' || $thread === self::PRIMARY)) {
            $stopReason = match ($status) {
                'turn_ended' => $this->threads[$thread]['stopReason'],
                'requires_action', 'retries_exhausted' => $status,
                default => null,
            };
            $events[] = [...$this->statusEvent('session.thread_status_', $status, $stopReason, $this->blockedOn($thread)), 'session_thread_id' => $thread, 'agent_name' => 'agent'];
        }

        $session = $sessionToo ? $this->sessionEvents($thread) : [];
        $this->append(...($status === 'running' ? [...$session, ...$events] : [...$events, ...$session]));
    }

    /**
     * The session's status follows the statuses of all its threads, or only the primary one's when that failed.
     *
     * @return list<array<string, mixed>>
     */
    private function sessionEvents(string $thread): array
    {
        $blocked = array_merge(...array_map(fn (string $id): array => $this->threads[$id]['status'] === 'requires_action' ? $this->blockedOn($id) : [], array_keys($this->threads)));
        $primary = $this->threads[self::PRIMARY];
        $retrieved = $this->retrievedStatus;
        $this->retrievedStatus = null;
        $session = match (true) {
            $primary['status'] === 'retries_exhausted' => ['idle', 'retries_exhausted', []],
            $this->status() !== 'idle' => [$primary['status'] === 'rescheduled' ? 'rescheduled' : 'running', null, []],
            $blocked !== [] => ['idle', 'requires_action', $blocked],
            default => ['idle', $primary['stopReason'], []],
        };
        $this->retrievedStatus = $retrieved;

        if (json_encode($session) === $this->sessionStatus || ($session[0] !== 'idle' && $thread !== self::PRIMARY)) {
            return [];
        }

        $this->sessionStatus = (string) json_encode($session);

        return [$this->statusEvent('session.status_', ...$session)];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function statusEvent(string $prefix, string $status, ?string $stopReason = null, array $ids = []): array
    {
        // the API doesn't promise that the IDs are in the order of the calls
        return $stopReason === null
            ? $this->event($prefix.$status)
            : $this->event($prefix.'idle', ['stop_reason' => ['type' => $stopReason, ...($stopReason === 'requires_action' ? ['event_ids' => array_reverse($ids)] : [])]]);
    }

    /**
     * @param  array<string, mixed>  ...$events
     */
    private function append(array ...$events): void
    {
        array_push($this->log, ...$events);
    }
}
