<?php

declare(strict_types=1);

use Anthropic\Contracts\SessionCallRecordContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\AuthenticationException;
use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Exceptions\UnserializableResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Tools\Mcp\Mcp;
use Anthropic\Tools\Sessions\CallsInMemory;
use Anthropic\Tools\Sessions\SessionCalls;
use Anthropic\Tools\Sessions\SessionToolCall;
use Anthropic\Tools\Sessions\SessionToolRunner;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

const PRIMARY = FakeSession::PRIMARY;
const CHILD = FakeSession::CHILD;

/**
 * The tool `lookup`, which notes what it ran for.
 *
 * @param  list<string>  $ran
 */
function lookupTool(array &$ran, ?Closure $does = null): Tool
{
    return Tool::make('lookup', function (string $id) use (&$ran, $does): mixed {
        $ran[] = $id;

        return $does === null ? "ran {$id}" : $does($id);
    }, 'Looks something up.');
}

/**
 * What a runner dealt with, as `outcome id`.
 *
 * @return list<string>
 */
function outcomes(iterable $calls): array
{
    return array_map(fn (SessionToolCall $call): string => "{$call->outcome} {$call->event->id}", [...$calls]);
}

/**
 * A session at `requires_action` for these calls.
 */
function sessionWaitingFor(array $calls, ?FakeSession $session = null, string $thread = PRIMARY): FakeSession
{
    $session ??= new FakeSession;
    $session->startTurn();
    $thread === PRIMARY || $session->startTurn($thread);
    $session->call($thread, ...$calls);

    if ($thread !== PRIMARY) {
        $session->endTurn();
    }

    $session->requireAction($thread);

    return $session;
}

test('it runs the call of a tool and sends its result, until the agent\'s turn ends', function () {
    $session = new FakeSession;
    $session->message();
    $session->steps = [
        fn () => $session->startTurn(),
        function () use ($session): void {
            $session->call(PRIMARY, ['call_1', 'lookup', ['input' => ['id' => 'one']]], ['call_2', 'lookup', ['input' => ['id' => 'two']]]);
            $session->requireAction();
        },
        function () use ($session): void {
            $session->takeInput();
            $session->takeInput();
        },
        fn () => $session->endTurn(),
    ];
    $ran = $heard = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)])->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$heard, $session): void {
        $heard[] = [$call['id'], $call['session_id'], $result['content'], $error, count($session->sentFor($call['id']))];
    });

    expect(outcomes($runner))->toBe(['answered call_1', 'answered call_2'])
        ->and($ran)->toBe(['one', 'two'])
        ->and($session->sentFor('call_1'))->toBe([['type' => 'user.custom_tool_result', 'custom_tool_use_id' => 'call_1', 'content' => [['type' => 'text', 'text' => 'ran one']], 'is_error' => false]])
        // before the result goes out
        ->and($heard)->toBe([['call_1', 'sesn_1', 'ran one', null, 0], ['call_2', 'sesn_1', 'ran two', null, 0]])
        ->and([$runner->endedBy(), $runner->stopReason(), $runner->waiting()])->toBe(['idle', 'end_turn', []])
        // two looks in a row that saw the same end it
        ->and(array_slice($session->pauses, -1))->toBe([1]);
});

test('each look asks for the events that matter, a page at a time', function () {
    $session = sessionWaitingFor([['call_1']]);
    $session->pageSize = 2;
    $ran = [];
    $requests = [];
    $client = Anthropic::factory()->withApiKey('foo')->withHttpClient($session)->withMiddleware(function ($request, $next) use (&$requests) {
        $requests[] = $request->getMethod().' '.$request->getUri()->getPath().' '.urldecode($request->getUri()->getQuery());

        return $next($request);
    })->make();

    expect(outcomes($client->sessions()->events()->toolRunner('sesn_1', [lookupTool($ran)])->runWaiting()))->toBe(['answered call_1'])
        ->and($requests[0])->toBe('GET /v1/sessions/sesn_1 ')
        ->and($requests[1])->toStartWith('GET /v1/sessions/sesn_1/events types[]=agent.tool_use&types[]=agent.mcp_tool_use&')
        ->and($requests[1])->toEndWith('&types[]=workflow_run.status_ended&limit=200')
        ->and($requests[2])->toEndWith('&limit=200&page=2');
});

test('a call that was answered before the idle that lists it doesn\'t end the run', function () {
    $session = new FakeSession;
    $session->startTurn();
    $session->call(PRIMARY, ['call_1'], ['server_1', 'bash', ['type' => 'agent.tool_use']]);
    $session->steps = [
        function () use ($session): void {
            $session->serverResult();
            $session->requireAction();
        },
        fn () => null,
        fn () => null,
        fn () => $session->takeInput(),
        function () use ($session): void {
            $session->call(PRIMARY, ['call_2']);
            $session->requireAction();
        },
    ];
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_1', 'answered call_2']);
});

test('the time a tool takes isn\'t quiet time, and one that an idle still lists keeps the run for 30 seconds of it', function () {
    $session = sessionWaitingFor([['call_1']], new FakeSession(logsResults: false, listsPending: false));
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran, function () use ($session): string {
        $session->now += 400;

        return 'slow';
    })]);

    expect(outcomes($runner))->toBe(['answered call_1'])
        ->and(array_sum($session->pauses))->toBeGreaterThanOrEqual(30)
        ->and(array_sum($session->pauses))->toBeLessThan(36)
        // often at first, then every few seconds
        ->and(array_slice($session->pauses, 0, 8))->toBe([1, 1, 1, 1, 1, 2, 2, 2])
        ->and(max($session->pauses))->toBe(5)
        ->and($runner->endedBy())->toBe('requires_action')
        // answered, whatever the history says
        ->and($runner->waiting())->toBe([]);
});

test('the primary thread takes a subagent\'s report after the session\'s turn ended', function (Closure $end) {
    $session = new FakeSession;
    $session->startTurn();
    $session->startTurn(CHILD);
    $session->endTurn();
    $end($session);
    $session->steps = [fn () => null, fn () => null, function () use ($session): void {
        $session->startTurn();
        $session->call(PRIMARY, ['call_1']);
        $session->requireAction();
    }];
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_1']);
})->with([
    'its turn ended' => [fn (FakeSession $session) => $session->endTurn(CHILD)],
    'its thread did' => [fn (FakeSession $session) => $session->terminateThread()],
]);

test('a session\'s turn that ends too early closes no subagent\'s call for good', function () {
    $session = sessionWaitingFor([['call_1']], thread: CHILD);
    $session->earlyEndTurn();
    $ran = [];
    $session->steps = [fn () => null, fn () => $session->requireActionAgain()];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_1']);
});

test('a call runs only when the first confirmation allows it, whoever sent it', function () {
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']]], new FakeSession(listsPending: false));
    // another person was faster, which the history doesn't show yet
    $session->confirm('call_1', 'deny');
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], fn (): bool => true);
    $session->steps = [fn () => null, fn () => $session->takeInput(), fn () => $session->endTurn()];

    expect(outcomes($runner))->toBe([])
        ->and($ran)->toBe([])
        ->and($runner->endedBy())->toBe('idle');
});

test('confirm decides on every call that needs it, and only a tool of its own runs', function () {
    $session = sessionWaitingFor([
        ['call_1', 'lookup', ['permission' => 'ask', 'input' => ['id' => 'one']]],
        ['call_2', 'lookup', ['permission' => 'ask']],
        ['call_3', 'lookup', ['permission' => 'ask']],
        // a permission nobody knew when this was written
        ['call_4', 'lookup', ['permission' => 'later', 'input' => ['id' => 'four']]],
        ['server_1', 'bash', ['type' => 'agent.tool_use', 'permission' => 'ask']],
        // an MCP server's tool can have the name of one of yours
        ['server_2', 'lookup', ['type' => 'agent.mcp_tool_use', 'permission' => 'ask']],
    ]);
    $asked = $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], function (SessionEvent $call, string $sessionId) use (&$asked): bool|string {
        $asked[] = "{$sessionId} {$call->id}";

        return match ($call->id) {
            'call_2' => 'Refunds need a manager.',
            'call_3' => false,
            default => true,
        };
    });
    $session->steps = array_fill(0, 20, fn () => $session->progress());

    expect(outcomes($runner))->toBe(['denied call_2', 'denied call_3', 'allowed server_1', 'allowed server_2', 'answered call_1', 'answered call_4'])
        ->and($ran)->toBe(['one', 'four'])
        // each once
        ->and($asked)->toBe(['sesn_1 call_1', 'sesn_1 call_2', 'sesn_1 call_3', 'sesn_1 call_4', 'sesn_1 server_1', 'sesn_1 server_2'])
        ->and($session->sentFor('call_2'))->toBe([['type' => 'user.tool_confirmation', 'tool_use_id' => 'call_2', 'result' => 'deny', 'deny_message' => 'Refunds need a manager.']])
        ->and($session->sentFor('call_3'))->toBe([['type' => 'user.tool_confirmation', 'tool_use_id' => 'call_3', 'result' => 'deny']])
        ->and($session->sentFor('call_1')[0])->toBe(['type' => 'user.tool_confirmation', 'tool_use_id' => 'call_1', 'result' => 'allow']);
});

test('a call without a decision waits for one, and confirm is asked again at each look', function () {
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']]]);
    $approved = null;
    $ran = [];
    $session->steps = [fn () => null, function () use (&$approved): void {
        $approved = true;
    }, fn () => $session->takeInput(), fn () => $session->takeInput(), fn () => $session->endTurn()];
    $told = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], function () use (&$approved): ?bool {
        return $approved;
    }, wait: 60);

    foreach ($runner as $call) {
        $told[] = [$call->outcome, $call->needsConfirmation()];
    }

    expect($told)->toBe([['waiting', true], ['answered', false]])
        ->and($runner->endedBy())->toBe('idle');
});

test('it ends at once when every call left waits for someone else, or after the wait', function (int $wait, int $paused) {
    $session = sessionWaitingFor([
        ['call_1', 'lookup', ['permission' => 'ask']],
        // a misspelt name, or another client's tool
        ['call_2', 'look_up'],
        ['call_3', 'lookup', ['permission' => 'deny']],
        ['server_1', 'bash', ['type' => 'agent.tool_use']],
    ]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], wait: $wait);

    expect(outcomes($runner))->toBe(['waiting call_1', 'waiting call_2'])
        ->and($runner->endedBy())->toBe('requires_action')
        ->and($runner->stopReason())->toBe('requires_action')
        ->and(array_map(fn (SessionEvent $call): ?string => $call->id, $runner->waiting()))->toBe(['call_1', 'call_2'])
        ->and(array_sum($session->pauses))->toBe($paused);
})->with([[0, 1], [10, 11]]);

test('a call that runs on is answered by finish(), from any process', function () {
    $session = sessionWaitingFor([['call_1']]);
    $given = null;
    $tool = Tool::make('lookup', function (string $id, ToolCall $call) use (&$given): ToolRunning {
        $given = $call;

        return new ToolRunning('Started.');
    }, 'Looks something up.');
    $runner = fakeSessionRunner($session, [$tool]);

    expect(outcomes($runner))->toBe(['running call_1'])
        ->and($given)->toEqual(new ToolCall('call_1', 'lookup', ['id' => 'call_1'], 'sesn_1'))
        ->and($session->sentFor('call_1'))->toBe([])
        ->and($runner->endedBy())->toBe('requires_action')
        ->and($runner->waiting()[0]->id)->toBe('call_1')
        // the next look doesn't run it again
        ->and(outcomes($runner->runWaiting()))->toBe([]);

    $events = $session->client()->sessions()->events();

    expect($events->finish('sesn_1', 'call_1', ['passed' => 12])->data[0]->type)->toBe('user.custom_tool_result')
        ->and($session->sentFor('call_1')[0]['content'])->toBe([['type' => 'text', 'text' => '{"passed":12}']])
        // a second result has no effect
        ->and($events->finish('sesn_1', 'call_1', 'again')->data)->toBe([]);
});

test('a result is made one the session takes', function (mixed $given, array $content, bool $isError = false) {
    $session = sessionWaitingFor([['call_1']]);
    $ran = [];
    fakeSessionRunner($session, [lookupTool($ran, fn () => $given instanceof Throwable ? throw $given : $given)])->runWaiting();

    expect($session->sentFor('call_1'))->toBe([['type' => 'user.custom_tool_result', 'custom_tool_use_id' => 'call_1', 'content' => $content, 'is_error' => $isError]]);
})->with([
    'nothing' => [null, [['type' => 'text', 'text' => '(no output)']]],
    'an empty text' => ['', [['type' => 'text', 'text' => '(no output)']]],
    'an empty block' => [[['type' => 'text', 'text' => '']], [['type' => 'text', 'text' => '(no output)']]],
    'text that isn\'t UTF-8' => ["caf\xE9", [['type' => 'text', 'text' => "caf\u{FFFD}"]]],
    'data' => [['total' => 2], [['type' => 'text', 'text' => '{"total":2}']]],
    'blocks' => [
        [['type' => 'text', 'text' => 'One', 'cache_control' => ['type' => 'ephemeral']], ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']], ['type' => 'search_result', 'source' => 'https://example.com', 'title' => 'Example', 'content' => [['type' => 'text', 'text' => 'Two', 'citations' => null]]]],
        [['type' => 'text', 'text' => 'One'], ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']], ['type' => 'search_result', 'source' => 'https://example.com', 'title' => 'Example', 'content' => [['type' => 'text', 'text' => 'Two']], 'citations' => ['enabled' => false]]],
    ],
    'a block a session doesn\'t take' => [[['type' => 'tool_reference', 'tool_name' => 'x']], [['type' => 'text', 'text' => '{"type":"tool_reference","tool_name":"x"}']]],
    'an error' => [new ToolError('Try later.'), [['type' => 'text', 'text' => 'Try later.']], true],
    'an error with an image' => [new ToolError([['type' => 'text', 'text' => 'Blank page.'], ['type' => 'image', 'source' => []]]), [['type' => 'text', 'text' => 'Blank page.'], ['type' => 'text', 'text' => '[image]']], true],
    'an exception' => [new RuntimeException('The database is down.'), [['type' => 'text', 'text' => 'Error: The database is down.']], true],
]);

test('onToolCall gets the exception a tool threw, and a ToolError as an answer', function () {
    $session = sessionWaitingFor([['call_1'], ['call_2']]);
    $thrown = new RuntimeException('Down.');
    $errors = $ran = [];
    fakeSessionRunner($session, [lookupTool($ran, fn (string $id) => throw ($id === 'call_1' ? $thrown : new ToolError('No.')))])
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$errors): void {
            $errors[] = [$error, $result['is_error']];
        })->runWaiting();

    expect($errors)->toBe([[$thrown, true], [null, true]]);
});

test('an MCP server gets the input as the agent wrote it', function () {
    $session = sessionWaitingFor([['call_1', 'search', ['input' => ['filters' => new stdClass, 'words' => []]]]]);
    $got = null;
    $tool = Mcp::tool(['name' => 'search', 'inputSchema' => ['type' => 'object']], function (string $name, array $arguments) use (&$got): array {
        $got = json_encode($arguments);

        return ['content' => [['type' => 'text', 'text' => 'Found.']]];
    });
    fakeSessionRunner($session, [$tool])->runWaiting();

    expect($got)->toBe('{"filters":{},"words":[]}');
});

test('a result the API refuses is followed by a short error', function () {
    $session = sessionWaitingFor([['call_1']]);
    $ran = [];
    $calls = fakeSessionRunner($session, [lookupTool($ran, fn (): string => str_repeat('x', 30_000))])->runWaiting();

    expect(outcomes($calls))->toBe(['answered call_1'])
        ->and($calls[0]->isError())->toBeTrue()
        ->and($calls[0]->result['content'][0]['text'])->toBe("The API refused the result of tool 'lookup': Request is too large");
});

test('a call whose result and error the API both refuse is left, and the next run sends the result once more', function () {
    $session = sessionWaitingFor([['call_1']]);
    $session->fail('send', 400, 2);
    $ran = [];
    $record = new CallsInMemory;
    $runner = fakeSessionRunner($session, [lookupTool($ran)], record: $record);

    expect(outcomes($runner))->toBe(['refused call_1'])
        ->and($runner->endedBy())->toBe('requires_action')
        ->and($session->counts()['send'])->toBe(2)
        // the process that goes on from it leaves it too
        ->and(outcomes(fakeSessionRunner($session, [lookupTool($ran)], record: $record)->resumeFrom($runner->state(), 5)->runWaiting()))->toBe([])
        // what refused it can be gone by the next run, such as a workspace that didn't allow the session's geography
        ->and(outcomes(fakeSessionRunner($session, [lookupTool($ran)], record: $record)))->toBe(['answered call_1'])
        ->and($session->sentFor('call_1')[2]['content'][0]['text'])->toBe('ran call_1')
        ->and($ran)->toBe(['call_1']);
});

test('a call closed while its tool ran is told apart', function () {
    $session = sessionWaitingFor([['call_1']]);
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran, function () use ($session): string {
        $session->interrupt();

        return 'late';
    })])))->toBe(['closed call_1']);
});

test('a call that has its result, or was denied, or whose thread is gone, never runs', function (Closure $build) {
    $ran = [];
    $runner = fakeSessionRunner($build(), [lookupTool($ran)]);

    expect(array_diff(outcomes($runner), ['waiting call_2']))->toBe([])->and($ran)->toBe([]);
})->with([
    'answered' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_1']]);
        $session->answer('call_1');

        return $session;
    }],
    'closed by an interrupt' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_1']]);
        $session->interrupt();

        return $session;
    }],
    'denied by a person' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']]]);
        $session->confirm('call_1', 'deny');

        return $session;
    }],
    'denied by the server' => [fn (): FakeSession => sessionWaitingFor([['call_1', 'lookup', ['permission' => 'deny']], ['call_2', 'other']])],
    'its thread is gone' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_1']], thread: CHILD);
        $session->terminateThread();

        return $session;
    }],
    'a result listed before its call' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_1']]);
        array_unshift($session->log, sessionEvent('user.custom_tool_result', 'sevt_copy', ['custom_tool_use_id' => 'call_1']));

        return $session;
    }],
]);

test('a call without a permission runs once an idle lists it, a subagent\'s at once', function () {
    $session = new FakeSession(customPermissions: false);
    $session->startTurn();
    $session->startTurn(CHILD);
    $session->call(CHILD, ['call_1']);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)]);

    expect(outcomes($runner->runWaiting()))->toBe(['answered call_1']);

    $session->takeInput(CHILD);
    $session->endTurn(CHILD);
    $session->call(PRIMARY, ['call_2']);

    expect(outcomes($runner->runWaiting()))->toBe([]);

    $session->requireAction();

    expect(outcomes($runner->runWaiting()))->toBe(['answered call_2']);
});

test('a thread\'s calls run in their order, and one another run started holds back the next', function () {
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']], ['call_2'], ['call_3', 'other']]);
    $ran = [];
    $record = new CallsInMemory;
    $runner = fakeSessionRunner($session, [lookupTool($ran)], record: $record);

    expect(outcomes($runner->runWaiting()))->toBe(['waiting call_1', 'waiting call_3']);

    $session->confirm('call_1');
    $record->start('call_1', ['state' => 'started', 'lost_at' => $session->now + 60]);

    expect(outcomes($runner->runWaiting()))->toBe(['taken call_1'])
        ->and($ran)->toBe([]);

    // with async tools, nothing waits its turn
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']], ['call_2']], new FakeSession(asyncTools: true));

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])->runWaiting()))->toBe(['waiting call_1', 'answered call_2']);
});

test('with a record, a run after a crash runs nothing twice', function (array $noted, array $outcomes, array $ran, ?string $sent) {
    $session = sessionWaitingFor([['call_1']]);
    $record = new CallsInMemory;
    $record->start('call_1', $noted + ['lost_at' => $session->now + 600]);
    $runs = [];
    $runner = fakeSessionRunner($session, [lookupTool($runs)], record: $record);
    $told = outcomes($runner);

    expect($told)->toBe($outcomes)
        ->and($runs)->toBe($ran)
        ->and($session->sentFor('call_1')[0]['content'][0]['text'] ?? null)->toBe($sent);
})->with([
    // killed in the tool: the run waits for it, since another process can still be at it
    'started' => [['state' => 'started'], ['taken call_1', 'answered call_1'], [], "The run of tool 'lookup' was lost: it may have done some or all of its work, and its outcome is unknown."],
    'its result kept, not sent' => [['state' => 'result', 'result' => ['type' => 'user.custom_tool_result', 'custom_tool_use_id' => 'call_1', 'content' => [['type' => 'text', 'text' => 'kept']], 'is_error' => false]], ['answered call_1'], [], 'kept'],
    'sent' => [['state' => 'sent'], [], [], null],
    'running on' => [['state' => 'running'], [], [], null],
]);

test('a record that keeps nothing runs no tool, and one that fails later loses no result', function () {
    $ran = [];
    $keepsNothing = new class implements SessionCallRecordContract
    {
        public function start(string $callId, array $state): bool
        {
            return false;
        }

        public function find(string $callId): ?array
        {
            return null;
        }

        public function put(string $callId, array $state): void {}
    };
    $breaks = new class extends CallsInMemory
    {
        public function put(string $callId, array $state): void
        {
            throw new RuntimeException('Too large to keep.');
        }
    };

    $runner = fakeSessionRunner(sessionWaitingFor([['call_1']]), [lookupTool($ran)], record: $keepsNothing);

    expect(fn () => $runner->runUntilDone())->toThrow(LogicException::class, 'it keeps nothing')
        ->and($ran)->toBe([]);

    $session = sessionWaitingFor([['call_1']]);

    expect(fn () => fakeSessionRunner($session, [lookupTool($ran)], record: $breaks)->runUntilDone())->toThrow(RuntimeException::class, 'Too large to keep.')
        ->and($session->sentFor('call_1'))->toHaveCount(1);
});

test('what a session goes on from by itself keeps the run', function (Closure $build, Closure $next) {
    $session = $build();
    $session->steps = [fn () => null, fn () => null, fn () => $next($session)];
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_9']);
})->with([
    'a message after the idle' => [function (): FakeSession {
        $session = new FakeSession;
        $session->startTurn();
        $session->endTurn();
        $session->message();

        return $session;
    }, $goesOn = function (FakeSession $session): void {
        $session->startTurn();
        $session->call(PRIMARY, ['call_9']);
        $session->requireAction();
    }],
    'an outcome to work toward' => [function (): FakeSession {
        $session = new FakeSession;
        $session->startTurn();
        $session->endTurn();
        $session->emit('user.define_outcome', ['description' => 'A report.']);

        return $session;
    }, $goesOn],
    'a workflow run that ended' => [function (): FakeSession {
        $session = new FakeSession;
        $session->startTurn();
        $session->emit('workflow_run.created', ['workflow_run_id' => 'wrun_1']);
        $session->endTurn();
        $session->emit('workflow_run.status_ended', ['workflow_run_id' => 'wrun_1', 'result' => ['type' => 'success']]);

        return $session;
    }, $goesOn],
    'a call its idle lists that can\'t be read yet' => [function (): FakeSession {
        $session = sessionWaitingFor([['call_9']]);
        $session->hidden = ['call_9'];

        return $session;
    }, fn (FakeSession $session) => $session->hidden = []],
    'a status ahead of its event' => [function (): FakeSession {
        $session = new FakeSession;
        $session->startTurn();
        $session->retrievedStatus = 'idle';

        return $session;
    }, function (FakeSession $session): void {
        $session->retrievedStatus = null;
        $session->call(PRIMARY, ['call_9']);
        $session->requireAction();
    }],
]);

test('an open workflow run holds a session whose turn failed for as long as it works', function (?string $then, bool $isHeld) {
    $session = new FakeSession;
    $session->startTurn();
    $session->emit('workflow_run.created', ['workflow_run_id' => 'wrun_1']);
    $then === null || $session->emit($then, ['workflow_run_id' => 'wrun_1']);
    $session->exhaustRetries();
    $runner = fakeSessionRunner($session, timeout: 600);

    expect($runner->runUntilDone())->toBe($isHeld ? 'timeout' : 'idle')
        ->and($runner->stopReason())->toBe('retries_exhausted');
})->with([
    'at work' => ['workflow_run.status_running', true],
    'paused' => ['workflow_run.status_idle', false],
    'started' => [null, true],
]);

test('a session that failed still takes the results it waited for, unless its scripts are gone', function (bool $asyncTools, array $outcomes) {
    $session = sessionWaitingFor([['call_1']], new FakeSession(asyncTools: $asyncTools));
    $session->exhaustRetries();
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])->runWaiting()))->toBe($outcomes);
})->with(['without async tools' => [false, ['answered call_1']], 'with them' => [true, []]]);

test('it ends with the session', function (Closure $end) {
    $session = new FakeSession;
    $session->startTurn();
    $session->steps = [fn () => $session->endTurn(), fn () => $end($session)];
    $session->message();
    $runner = fakeSessionRunner($session);

    expect($runner->runUntilDone())->toBe('terminated')
        ->and($runner->stopReason())->toBeNull();
})->with([
    'archived' => [fn (FakeSession $session) => $session->archive()],
    'deleted' => [fn (FakeSession $session) => $session->delete()],
]);

test('a new session nobody wrote to ends it at the second look', function () {
    $session = new FakeSession;
    $runner = fakeSessionRunner($session);

    expect($runner->runUntilDone())->toBe('idle')
        ->and($runner->stopReason())->toBeNull()
        ->and($session->counts())->toBe(['get' => 2, 'list' => 2]);
});

test('a timeout ends it between calls and cuts its last pause', function () {
    $session = sessionWaitingFor([['call_1'], ['call_2']]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran, function () use ($session): string {
        $session->now += 100;

        return 'slow';
    })], timeout: 60);

    expect(outcomes($runner))->toBe(['answered call_1'])
        ->and($runner->endedBy())->toBe('timeout');

    $session = new FakeSession;
    $session->startTurn();

    expect(fakeSessionRunner($session, timeout: 8)->runUntilDone())->toBe('timeout')
        ->and($session->pauses)->toBe([1, 1, 1, 1, 1, 2, 1]);
});

test('a failure that can pass is tried again, after what the API asks for', function () {
    $session = sessionWaitingFor([['call_1']]);
    $session->fail('get', null);
    $session->fail('get', 500);
    $session->fail('get', 429);
    $session->fail('get', 'none');
    $session->fail('list', null);
    $session->fail('list', 'broken');
    $session->fail('list', null);
    // the result arrived, and its answer was lost
    $session->fail('send', 'none', taken: true);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)]);

    expect(outcomes($runner))->toBe([])
        ->and($ran)->toBe(['call_1'])
        ->and($session->counts()['send'])->toBe(1)
        // one after the lost answer, then what each failure doubles, or a rate limit asks for
        ->and(array_slice($session->pauses, 0, 5))->toBe([1, 2, 7, 8, 10]);
});

test('a result that didn\'t arrive is sent again without running the tool', function () {
    $session = sessionWaitingFor([['call_1']]);
    $session->fail('send', 'none');
    $session->fail('send', 529);
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_1'])
        ->and($ran)->toBe(['call_1'])
        ->and($session->counts()['send'])->toBe(3);
});

test('what the API refuses is thrown', function (string $kind, int|string $status, string $class, bool $afterOne = false) {
    $session = sessionWaitingFor([['call_1']]);
    $afterOne && $session->fail($kind, null);
    $session->fail($kind, $status);
    $ran = [];

    expect(fn () => fakeSessionRunner($session, [lookupTool($ran)])->runUntilDone())->toThrow($class);
})->with([
    'a key' => ['get', 401, AuthenticationException::class],
    'a session that isn\'t there' => ['get', 404, NotFoundException::class],
    // nobody knows yet that the request can be sent at all
    'the first answer broken' => ['list', 'broken', UnserializableResponse::class],
    'a result' => ['send', 403, ErrorException::class],
]);

test('runWaiting does what waits now and throws what fails', function () {
    $session = sessionWaitingFor([['call_1'], ['call_2'], ['call_3']]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran, function () use ($session): string {
        $session->now += 20;

        return 'ok';
    })]);

    expect(outcomes($runner->runWaiting(seconds: 30)))->toBe(['answered call_1', 'answered call_2'])
        ->and($runner->endedBy())->toBeNull()
        ->and($runner->isCut())->toBeTrue()
        ->and(outcomes($runner->runWaiting()))->toBe(['answered call_3'])
        ->and($runner->isCut())->toBeFalse()
        ->and($session->pauses)->toBe([]);

    $session->fail('get', 'none');

    expect(fn () => $runner->runWaiting())->toThrow(ConnectionException::class);
});

test('runWaiting in a follow() loop takes the event that came, and asks nothing for one no call waits behind', function () {
    $session = new FakeSession(asyncTools: true);
    $session->startTurn();
    $session->call(PRIMARY, ['call_1']);
    $session->hidden = ['call_1'];
    $event = SessionEvent::from($session->log[array_key_last($session->log)]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)]);

    foreach (['agent.message', 'session.status_running', 'event_delta', 'agent.tool_use'] as $type) {
        expect($runner->runWaiting(SessionEvent::from(sessionEvent($type, 'sevt_x', ['evaluated_permission' => 'allow']))))->toBe([]);
    }

    expect($session->requests)->toBe([])
        ->and(outcomes($runner->runWaiting()))->toBe([])
        ->and(outcomes($runner->runWaiting($event)))->toBe(['answered call_1'])
        ->and(outcomes($runner->runWaiting($event)))->toBe([])
        ->and($ran)->toBe(['call_1']);
});

test('a runner goes on from what another process learned', function () {
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']], ['call_2', 'other']]);
    $first = fakeSessionRunner($session);

    expect(outcomes($first->runWaiting()))->toBe(['waiting call_1', 'waiting call_2'])
        ->and($first->endedBy())->toBeNull();

    $state = json_decode((string) json_encode($first->state()), true);
    $second = fakeSessionRunner($session)->resumeFrom($state, 5);

    expect($second->runWaiting())->toBe([])
        ->and($second->endedBy())->toBe('requires_action')
        ->and($second->state()['quiet'])->toBe(5);

    $session->delete();
    $third = fakeSessionRunner($session)->resumeFrom($state, 5);

    expect($third->runWaiting())->toBe([])
        ->and($third->endedBy())->toBe('terminated');
});

test('it takes tools an agent can have, each name once', function () {
    $tool = Tool::make('lookup', fn (): string => 'x');
    $session = new FakeSession;

    expect(fn () => fakeSessionRunner($session, [new WaitTool]))->toThrow(InvalidArgumentException::class, 'answers no custom tool')
        ->and(fn () => fakeSessionRunner($session, [Mockery::mock(ToolContract::class, ['toArray' => ['type' => 'browser_toolset_20260801']])]))->toThrow(InvalidArgumentException::class, 'answers no custom tool')
        ->and(fn () => fakeSessionRunner($session, [$tool, $tool]))->toThrow(InvalidArgumentException::class, 'Two tools are named [lookup]');
});

test('a request the HTTP client can\'t send isn\'t tried forever', function () {
    $client = Anthropic::factory()->withApiKey('foo')->withHttpClient(new class implements ClientInterface
    {
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            throw new class('Bad URL') extends Exception implements ClientExceptionInterface {};
        }
    })->make();

    expect(fn () => (new SessionToolRunner($client->sessions(), 'sesn_1'))->runUntilDone())->toThrow(TransporterException::class);
});

test('a session at work keeps the run, however long nothing happens', function () {
    $session = new FakeSession;
    $session->startTurn();

    expect(fakeSessionRunner($session, timeout: 600)->runUntilDone())->toBe('timeout')
        ->and(array_sum($session->pauses))->toBe(600);
});

test('quiet time starts over with what the runner does, and failed looks don\'t use it up', function () {
    $record = new CallsInMemory;
    $session = sessionWaitingFor([['call_1']], new FakeSession(logsResults: false, listsPending: false));
    $record->start('call_1', ['state' => 'started', 'lost_at' => $session->now + 100]);

    // another run had the call for 100 seconds; the answer needs time of its own to show
    expect(outcomes(fakeSessionRunner($session, record: $record, tools: [Tool::make('lookup', fn (): string => 'x')])))->toBe(['taken call_1', 'answered call_1'])
        ->and(array_sum($session->pauses))->toBeGreaterThanOrEqual(130);

    $session = new FakeSession;
    $session->startTurn();
    $session->endTurn();
    $session->message();
    $session->fail('get', null);
    $session->fail('get', 500, 6);
    $session->steps = [...array_fill(0, 7, fn () => null), function () use ($session): void {
        $session->startTurn();
        $session->call(PRIMARY, ['call_2']);
        $session->requireAction();
    }];
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe(['answered call_2'])
        ->and(array_slice($session->pauses, 0, 7))->toBe([1, 1, 2, 4, 8, 10, 10]);
});

test('a result neither the record nor the API took goes out at the next look', function () {
    $session = sessionWaitingFor([['call_1']]);
    $session->fail('send', 'none');
    $ran = [];
    $record = new class extends CallsInMemory
    {
        public function put(string $callId, array $state): void
        {
            throw new RuntimeException('Too large to keep.');
        }
    };

    $runner = fakeSessionRunner($session, [lookupTool($ran)], record: $record);

    expect(fn () => $runner->runUntilDone())->toThrow(RuntimeException::class, 'Too large to keep.')
        ->and($ran)->toBe(['call_1'])
        ->and(array_column($session->sentFor('call_1'), 'is_error'))->toBe([false, false])
        ->and($session->pauses)->toBe([1]);
});

test('events that become readable out of order change nothing', function () {
    $read = function (bool $asyncTools, array ...$events): SessionCalls {
        $calls = new SessionCalls($asyncTools);
        array_map(fn (array $event) => $calls->add(SessionEvent::from($event)), $events);

        return $calls;
    };
    $call = fn (string $id, array $fields = []): array => sessionEvent('agent.custom_tool_use', $id, ['name' => 'lookup', 'input' => [], 'evaluated_permission' => 'allow', ...$fields]);
    $idle = sessionEvent('session.status_idle', 'sevt_idle', ['stop_reason' => ['type' => 'requires_action', 'event_ids' => ['call_1']]]);

    // the end of a thread before a call it had made
    expect($read(false, sessionEvent('session.thread_status_running', 'sevt_1', ['session_thread_id' => PRIMARY]), sessionEvent('session.thread_status_terminated', 'sevt_2', ['session_thread_id' => CHILD]), $call('call_1', ['session_thread_id' => CHILD]))->open())->toBe([])
        // the idle before the call it lists
        ->and(array_keys($read(false, $idle, $call('call_1'))->open()))->toBe(['call_1'])
        // the confirmation before the call it's for
        ->and($read(false, sessionEvent('user.tool_confirmation', 'sevt_3', ['tool_use_id' => 'call_1', 'result' => 'deny']), $call('call_1', ['evaluated_permission' => 'ask']))->open())->toBe([]);

    // a call made since the newest idle, whose answer the history doesn't show yet
    $calls = $read(true, $call('call_1', ['name' => 'other']), $idle, $call('call_2'));

    expect($calls->goesOn(['call_2' => true], []))->toBeTrue()
        ->and($calls->goesOn([], []))->toBeFalse();
});

test('a call that closed while a person was asked, or while the caller had another, isn\'t run', function (Closure $end) {
    $session = sessionWaitingFor([['call_1', 'other'], ['call_2'], ['server_1', 'bash', ['type' => 'agent.tool_use', 'permission' => 'ask']]]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], function () use ($session, $end): ?bool {
        $session->now += 90;
        $end($session);

        return null;
    });

    expect(outcomes($runner))->toBe(['waiting call_1', 'waiting server_1'])
        ->and($ran)->toBe([]);
})->with([
    'interrupted' => [fn (FakeSession $session) => $session->state === 'live' && $session->threads[PRIMARY]['batch'] !== [] ? $session->interrupt() : null],
    'archived' => [fn (FakeSession $session) => $session->state === 'live' ? $session->archive() : null],
]);

test('a session deleted while a tool or a person was at it ends the run', function () {
    $ran = [];
    $session = sessionWaitingFor([['call_1']]);
    $runner = fakeSessionRunner($session, [lookupTool($ran, function () use ($session): string {
        $session->delete();

        return 'late';
    })]);

    expect(outcomes($runner))->toBe(['closed call_1'])->and($runner->endedBy())->toBe('terminated');

    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']], ['call_2'], ['call_3', 'lookup', ['permission' => 'ask']], ['call_4', 'other']], new FakeSession(asyncTools: true));
    $asked = 0;
    $runner = fakeSessionRunner($session, [lookupTool($ran)], function () use ($session, &$asked): bool {
        $asked++;
        $session->delete();

        return true;
    });

    expect(outcomes($runner))->toBe([])
        ->and($runner->endedBy())->toBe('terminated')
        // nobody is asked about a session that's gone
        ->and($asked)->toBe(1)
        ->and($ran)->toBe(['call_1']);
});

test('a result JSON can\'t hold is mended, or answered as an error', function (mixed $given, array $content, bool $isError) {
    $session = sessionWaitingFor([['call_1']]);
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran, fn (): mixed => $given)])->runWaiting()))->toBe(['answered call_1'])
        ->and($session->sentFor('call_1')[0]['content'])->toBe($content)
        ->and($session->sentFor('call_1')[0]['is_error'])->toBe($isError);
})->with([
    'a document in another encoding' => [
        [['type' => 'document', 'title' => "caf\xE9", 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => "na\xEFve"], 'citations' => ['enabled' => true], 'cache_control' => ['type' => 'ephemeral']]],
        // without the fields a session's document doesn't have
        [['type' => 'document', 'title' => "caf\u{FFFD}", 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => "na\u{FFFD}ve"]]],
        false,
    ],
    'a search result in another encoding' => [
        [['type' => 'search_result', 'source' => 'https://example.com', 'title' => "caf\xE9", 'content' => []]],
        [['type' => 'search_result', 'source' => 'https://example.com', 'title' => "caf\u{FFFD}", 'content' => [], 'citations' => ['enabled' => false]]],
        false,
    ],
    'a number JSON has no form for' => [[['type' => 'image', 'source' => ['size' => INF]]], [['type' => 'text', 'text' => "The tool's result can't be sent: Inf and NaN cannot be JSON encoded"]], true],
]);

test('runWaiting returns what it did before a request failed at its next go', function () {
    $session = sessionWaitingFor([['call_1', 'other'], ['call_2'], ['call_3']]);
    $session->fail('send', null);
    $session->fail('send', 'none');
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)]);

    expect(fn () => $runner->runWaiting())->toThrow(ConnectionException::class)
        ->and(outcomes($runner->runWaiting()))->toBe(['waiting call_1', 'answered call_2', 'answered call_3'])
        ->and($runner->runWaiting())->toBe([]);
});

test('a reason to deny is one the API takes', function (string $reason, string $sent) {
    $session = sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']]]);
    fakeSessionRunner($session, confirm: fn (): string => $reason)->runWaiting();

    expect($session->sentFor('call_1')[0]['deny_message'])->toBe($sent);
})->with(['too long' => [str_repeat('é', 10_001), str_repeat('é', 10_000)], 'in another encoding' => ["caf\xE9", "caf\u{FFFD}"]]);

test('a run cut at its time says what\'s left', function () {
    $session = sessionWaitingFor([['call_1', 'other'], ['call_2']]);
    $ran = [];
    $runner = fakeSessionRunner($session, [lookupTool($ran)], timeout: 0);

    expect(outcomes($runner))->toBe(['waiting call_1'])
        ->and($runner->endedBy())->toBe('timeout')
        ->and(array_map(fn (SessionEvent $call): ?string => $call->id, $runner->waiting()))->toBe(['call_1', 'call_2']);
});

test('a connection the caller\'s own code lost isn\'t the API\'s', function () {
    $lost = new ConnectionException(new class('Down') extends Exception implements ClientExceptionInterface {});
    $ran = [];

    expect(fn () => fakeSessionRunner(sessionWaitingFor([['call_1']]), [lookupTool($ran)])->onToolCall(fn () => throw $lost)->runUntilDone())->toThrow($lost)
        ->and(fn () => fakeSessionRunner(sessionWaitingFor([['call_1', 'lookup', ['permission' => 'ask']]]), confirm: fn () => throw $lost)->runUntilDone())->toThrow($lost);
});

test('a call that was allowed waits for its tool, and no longer for a person', function () {
    $session = sessionWaitingFor([['call_1', 'look_up', ['permission' => 'ask']]]);
    $runner = fakeSessionRunner($session);
    $first = $runner->runWaiting();
    $session->confirm('call_1');
    $second = $runner->runWaiting();

    expect(array_map(fn (SessionToolCall $call): array => [$call->outcome, $call->needsConfirmation()], [...$first, ...$second]))->toBe([['waiting', true], ['waiting', false]]);
});

test('a subagent that failed with a call open holds the run until the session says so', function (bool $asyncTools, array $outcomes) {
    $session = new FakeSession(asyncTools: $asyncTools);
    $session->startTurn();
    $session->startTurn(CHILD);
    $session->call(CHILD, ['call_1']);
    $session->exhaustRetries(CHILD);
    $session->endTurn();
    $session->steps = [fn () => null, fn () => null, fn () => $asyncTools ? null : $session->requireAction(CHILD)];
    $ran = [];

    expect(outcomes(fakeSessionRunner($session, [lookupTool($ran)])))->toBe($outcomes);
})->with(['without async tools' => [false, ['answered call_1']], 'with them' => [true, []]]);

test('finish() with an ID JSON can\'t hold fails as any request with one does', function () {
    expect(fn () => (new FakeSession)->client()->sessions()->events()->finish('sesn_1', "call_\xE9", 'Done.'))->toThrow(JsonException::class);
});

test('a 404 to what it sends ends the run though the session can still be read', function (array $call, array $outcomes) {
    $session = sessionWaitingFor([$call]);
    $session->fail('send', 404, 5);
    $ran = [];
    $record = new CallsInMemory;
    $runner = fakeSessionRunner($session, [lookupTool($ran)], fn (): bool => true, $record);

    expect(outcomes($runner))->toBe($outcomes)
        ->and($runner->endedBy())->toBe('terminated')
        ->and($session->counts()['send'])->toBe(1)
        // a result is kept for a run that gets through
        ->and($record->find('call_1')['state'] ?? null)->toBe($outcomes === [] ? null : 'result');
})->with(['a result' => [['call_1'], ['closed call_1']], 'a decision' => [['call_1', 'lookup', ['permission' => 'ask']], []]]);
