<?php

declare(strict_types=1);

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Factory;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Tools\BaseToolRunner;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;

/**
 * The last message of a request's history.
 *
 * @return array<string, mixed>
 */
function lastSent(AsyncToolsApi $api, int $request): array
{
    return $api->histories[$request][count($api->histories[$request]) - 1];
}

dataset('kinds', [
    'whole' => [['thread' => true]],
    'streamed' => [['thread' => true, 'stream' => true]],
    'eager' => [['thread' => true, 'stream' => true, 'eager' => true]],
    'without a thread' => [['thread' => false]],
    'eager, without a thread' => [['thread' => false, 'stream' => true, 'eager' => true]],
]);

test('Claude goes on past a tool that still runs, and the outcome given in the loop goes with the next request', function (array $kind) {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests(), listsPackages()]),
        resumable('tool_use', [says('The tests are running.'), waits()]),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $ran = [];
    $runner = asyncRun($api, ...$kind)->onToolCall(function (array $call) use (&$ran): void {
        $ran[] = $call['name'];
    });
    $turns = 0;

    foreach ($runner as $item) {
        $reply = $item instanceof CreateResponse ? $item : $item->finalMessage();

        if (++$turns === 2) {
            expect($runner->runningCalls())->toBe([runsTests()])
                ->and($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
                ->and($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeFalse();
        }
    }

    expect($reply->content[0]->text)->toBe('test_login failed.')
        ->and(lastSent($api, 1)['content'])->toBe([stillRuns(), resultOf('toolu_list', 'api, web')])
        ->and(lastSent($api, 2)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)])
        ->and($runner->runningCalls())->toBe([])
        // nothing runs a wait
        ->and($ran)->toBe(['run_tests', 'list_packages']);
})->with('kinds');

test('a run ends when Claude only waits or ends its turn, and another over the stored thread goes on with the outcome', function (string $stop) {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        $stop === 'tool_use' ? resumable('tool_use', [waits()]) : resumable('end_turn', [says('I will tell you when they are done.')]),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $thread = asyncThread($api);
    $runner = asyncRun($api, thread: $thread);

    expect($runner->runUntilDone()->stop_reason)->toBe($stop)
        ->and($runner->runningCalls())->toBe([runsTests()])
        ->and($api->requests)->toHaveCount(2);

    $thread = asyncThread($api)->restore(json_encode($thread->toArray()));

    // nothing has come yet: no request is sent
    expect(asyncRun($api, thread: $thread, message: null)->runUntilDone()->stop_reason)->toBe($stop)
        ->and($api->requests)->toHaveCount(2)
        ->and($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and(asyncRun($api, thread: $thread, message: null)->runUntilDone()->content[0]->text)->toBe('test_login failed.')
        ->and(lastSent($api, 2)['content'])->toBe([...($stop === 'tool_use' ? [resultOf('toolu_wait', NEWS)] : []), resultOf('toolu_api', ASYNC_OUTCOME)]);
})->with(['tool_use', 'end_turn']);

test('a run that sends nothing leaves the thread the tools it was created with', function (?Closure $until) {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('Halfway.')])));
    $thread = waitingThread($api);
    $reworded = Tool::make('run_tests', fn (string $package): string => $package, 'Run every test of one package.');
    asyncRun($api, [$reworded, new WaitTool(600, $until)], thread: $thread, message: null)->runUntilDone();

    expect($api->requests)->toHaveCount(2)
        ->and($thread->send(['role' => 'user', 'content' => 'How far is it?'])->content[0]->text)->toBe('Halfway.')
        ->and($api->body(2)['thread']['type'])->toBe('continue');
})->with(['ended' => [null], 'until gave up' => [fn (): Closure => fn (): null => null]]);

test('a run that sends nothing leaves a restored thread the handlers it was given', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('tool_use', [runsTests('web')]), resumable('end_turn', [says('Both run.')])));
    $thread = asyncThread($api)->restore(json_encode(waitingThread($api)->toArray()));
    asyncRun($api, thread: $thread, message: null)->runUntilDone();
    asyncRun($api, [], thread: $thread, message: ['role' => 'user', 'content' => 'And the web package?'])->runUntilDone();

    expect(lastSent($api, 3)['content'])->toBe([stillRuns('web')]);
});

test('the wait tool\'s until holds the run, with the seconds it may take, and brings the outcome', function (array $kind) {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('tool_use', [waits(seconds: 120)]),
        resumable('end_turn', [says('Halfway there.')]),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $held = [];
    $wait = new WaitTool(600, function (BaseToolRunner $runner, ?int $seconds) use (&$held): void {
        $held[] = $seconds;
        count($held) === 1 ? $runner->progress('toolu_api', '120 of 228 done.') : $runner->finish('toolu_api', ASYNC_OUTCOME);
    });

    foreach ($runner = asyncRun($api, [slowTool(), $wait], ...$kind) as $item) {
        // read by the runner
    }

    // the wait's own limit is the smaller one, and a turn that ended has only the tool's
    expect($held)->toBe([120, 600])
        ->and(lastSent($api, 2)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', '120 of 228 done.', 'running')])
        ->and(lastSent($api, 3)['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)])
        ->and($api->requests)->toHaveCount(4);
})->with('kinds');

test('a message until pushes goes after the answer to the wait, and takes nothing over', function (array $kind) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('tool_use', [listsPackages()]), resumable('end_turn', [says('api and web.')]));
    $wait = new WaitTool(until: function (BaseToolRunner $runner, ?int $seconds): void {
        $seconds === null && count($runner->runningCalls()) === 1 && $runner->getParams()['messages'][3]['content'][0]['type'] === 'tool_use' && count($runner->getParams()['messages']) === 4
            && $runner->pushMessages(['role' => 'user', 'content' => 'Which packages are there?']);
    });

    asyncRun($api, [slowTool(), packagesTool(), $wait], ...$kind)->runUntilDone();

    expect(array_slice($api->histories[2], -2))->toBe([
        ['role' => 'user', 'content' => [resultOf('toolu_wait', 'No news. The wait ended after 0 seconds. '.REPLY_NOW)]],
        ['role' => 'user', 'content' => 'Which packages are there?'],
    ])
        ->and(lastSent($api, 3)['content'])->toBe([resultOf('toolu_list', 'api, web')])
        // Claude ended its turn, and until brought nothing: the run ends
        ->and($api->requests)->toHaveCount(4);
})->with('kinds');

test('a wait whose time is over goes on without news, and one until leaves early ends the run', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits(seconds: 1)]), resumable('tool_use', [waits('toolu_wait2')]));
    $wait = new WaitTool(until: fn (BaseToolRunner $runner, ?int $seconds) => $seconds === null ?: sleep($seconds));
    $final = asyncRun($api, [slowTool(), $wait])->runUntilDone();

    expect(lastSent($api, 2)['content'])->toBe([resultOf('toolu_wait', 'No news. The wait ended after 1 seconds.')])
        ->and($final->content[0]->id)->toBe('toolu_wait2')
        ->and($api->requests)->toHaveCount(3);
});

test('a wait with nothing running, or beside a server tool still at work, is answered at once', function (array $kind) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'test_login']];
    $api = new AsyncToolsApi(resumable('tool_use', [waits('toolu_wait0')]), resumable('tool_use', [runsTests()]), resumable('tool_use', [$search, waits()]), resumable('end_turn', [says('Running.')]));
    asyncRun($api, ...$kind)->runUntilDone();

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_wait0', 'No call is running.')])
        ->and(lastSent($api, 3)['content'])->toBe([resultOf('toolu_wait', 'No news. The wait ended after 0 seconds.')]);
})->with('kinds');

test('an update alone doesn\'t carry a run on, and goes with the outcome', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);

    foreach (asyncRun($api, thread: $thread) as $reply) {
        $reply->stop_reason === 'tool_use' && count($api->requests) === 2 && $thread->progress('toolu_api', '120 of 228 done.');
    }

    expect($api->requests)->toHaveCount(2)
        ->and($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue();

    asyncRun($api, thread: $thread, message: null)->runUntilDone();

    expect(lastSent($api, 2)['content'][1])->toBe(resultOf('toolu_api', "120 of 228 done.\n".ASYNC_OUTCOME));
});

test('a job that ends inside the handler, or before the reply does, gives the call its only result', function (array $kind) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests(), listsPackages()]), resumable('end_turn', [says('test_login failed.')]));
    $runner = null;
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner): ToolRunning {
        // a queue that runs its jobs at once
        expect($runner->finish($call->id, ASYNC_OUTCOME))->toBeTrue();

        return new ToolRunning('Started job 12. The tests are still running.');
    });
    $runner = asyncRun($api, [$tool, packagesTool(), new WaitTool], ...$kind);
    $runner->runUntilDone();

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME), resultOf('toolu_list', 'api, web')])
        ->and($api->requests)->toHaveCount(2);
})->with('kinds');

test('a caller who takes over the turn that brought an outcome loses none of it', function (array $kind) {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('tool_use', [waits()]),
        resumable('tool_use', [says('test_login failed.'), listsPackages()]),
        resumable('end_turn', [says('api and web.')]),
    );
    $runner = asyncRun($api, ...$kind);

    foreach ($runner as $item) {
        $results = $runner->generateToolResponse();

        if (count($api->requests) === 2) {
            expect($results)->toBeNull();
            $runner->finish('toolu_api', ASYNC_OUTCOME);
        }

        if (count($api->requests) === 3) {
            // as the docs show it, with a cache breakpoint on the results
            $results['content'][0]['cache_control'] = ['type' => 'ephemeral'];
            $runner->pushMessages($item instanceof CreateResponse ? $item : $item->finalMessage(), $results);
        }
    }

    expect($api->histories[3][4]['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)])
        ->and($api->histories[3])->toHaveCount(7);
})->with('kinds');

test('a running result needs the wait tool, and a call of code execution takes it as its only one', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]));
    $runner = asyncRun($api, [slowTool()]);

    expect(fn () => $runner->runUntilDone())->toThrow(InvalidArgumentException::class, 'The [run_tests] tool answered that it\'s still running')
        ->and($api->requests)->toHaveCount(1);

    $call = runsTests() + ['caller' => ['type' => 'code_execution_20250825', 'tool_id' => 'srvtoolu_1']];
    $api = new AsyncToolsApi(resumable('tool_use', [$call]), resumable('end_turn', [says('Started.')]));
    asyncRun($api)->runUntilDone();

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_api', 'Started the tests of api. They are still running.')]);
});

test('the wait tool\'s name is its own, and it stays among the tools', function () {
    $api = new AsyncToolsApi;
    $other = Tool::make('wait', fn (): string => 'done');

    expect(fn () => asyncRun($api, [$other, new WaitTool]))->toThrow(InvalidArgumentException::class, 'another one')
        ->and(fn () => asyncRun($api)->setMessagesParams(['tools' => [$other, new WaitTool]]))->toThrow(InvalidArgumentException::class, 'another one')
        ->and(fn () => asyncRun($api, [slowTool()])->addTools(new WaitTool))->toThrow(InvalidArgumentException::class, 'in `tools` alone')
        ->and(fn () => asyncRun($api)->addTools($other))->toThrow(InvalidArgumentException::class, 'in `tools` alone')
        ->and(fn () => asyncRun($api)->removeTools('wait'))->toThrow(InvalidArgumentException::class, 'can\'t remove the wait tool');
});

test('a tool of your own named wait, or a handler of yours for the wait tool, runs as any tool', function (array $definition) {
    $mine = new class($definition) implements ToolContract
    {
        /** @param array<string, mixed> $definition */
        public function __construct(private array $definition) {}

        public function toArray(): array
        {
            return $this->definition;
        }

        public function handles(CreateResponseContent|array $toolUse): bool
        {
            return $toolUse['name'] === 'wait';
        }

        public function result(CreateResponseContent|array $toolUse): array
        {
            return resultOf($toolUse['id'], 'Waited.');
        }
    };
    $api = new AsyncToolsApi(resumable('tool_use', [waits()]), resumable('end_turn', [says('Done.')]));
    asyncRun($api, [$mine])->runUntilDone();

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_wait', 'Waited.')]);
})->with(['a tool' => [['name' => 'wait', 'input_schema' => ['type' => 'object']]], 'a handler' => [['type' => 'wait_20261101', 'name' => 'wait']]]);

test('a refusal takes a run back to the last place it had gone on from, and the call it ran keeps its outcome once', function () {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('end_turn', [says('Running.')]),
        resumable('refusal', []),
        resumable('end_turn', [says('Done.')]),
    );
    $thread = asyncThread($api);
    $wait = new WaitTool(600, function (BaseToolRunner $runner): void {
        $runner->finish('toolu_api', ASYNC_OUTCOME);
        $runner->pushMessages(['role' => 'user', 'content' => 'Something refused.']);
    });

    expect(asyncRun($api, [slowTool(), $wait], thread: $thread, parameters: ['tool_choice' => ['type' => 'auto']])->runUntilDone()->stop_reason)->toBe('refusal')
        ->and($thread->messages())->toHaveCount(4)
        ->and($thread->lastMessage()->content[0]->text)->toBe('Running.');

    $thread->send(['role' => 'user', 'content' => 'And now?']);

    expect(array_slice($api->histories[3], -2))->toBe([['role' => 'user', 'content' => [resultOf('toolu_api', ASYNC_OUTCOME)]], ['role' => 'user', 'content' => 'And now?']]);
});

test('a run refused over an outcome alone ends its call without it', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('refusal', []), resumable('end_turn', [says('It was withheld.')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', 'something refused');

    expect(asyncRun($api, thread: $thread, message: null)->runUntilDone()->stop_reason)->toBe('refusal');
    $thread->send();

    expect(lastSent($api, 3)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', 'run_tests: This tool call has finished. Its output was withheld.')]);
});

test('compaction on demand throws once a call ran on, and one asked for before is dropped', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('Done.')]));
    $runner = asyncRun($api, thread: $thread);

    foreach ($runner as $index => $reply) {
        if ($index === 0) {
            $runner->compactBeforeNextTurn();
        } else {
            expect(fn () => $runner->compactBeforeNextTurn())->toThrow(LogicException::class, 'threshold');
            $runner->finish('toolu_api', ASYNC_OUTCOME);
        }
    }

    expect($api->requests)->toHaveCount(3);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('what comes after the run is in getParams(), so a history kept from it loses nothing', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('test_login failed.')]));
    $runner = asyncRun($api, thread: $thread);
    $runner->runUntilDone();

    expect($runner->getParams()['messages'])->toHaveCount(4)
        ->and($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue();

    $parameters = $runner->getParams();
    unset($parameters['tools']);
    $final = $api->client(fn (Factory $factory): Factory => $factory)->messages()->toolRunner($parameters, [slowTool(), new WaitTool(600)], thread: $thread)->runUntilDone();

    expect($final->content[0]->text)->toBe('test_login failed.')
        ->and(lastSent($api, 2)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('until isn\'t asked to hold a run that may send no more, and its exception leaves the thread as it is', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);
    $held = 0;
    $wait = new WaitTool(600, function () use (&$held): void {
        $held++;
        throw new RuntimeException('The job store is down.');
    });

    asyncRun($api, [slowTool(), $wait], thread: $thread, maxIterations: 2)->runUntilDone();
    expect($held)->toBe(0)
        ->and(fn () => asyncRun($api, [slowTool(), $wait], thread: $thread, message: null)->runUntilDone())->toThrow(RuntimeException::class, 'The job store is down.')
        ->and($thread->finish('toolu_api', new ToolError('exit code 1')))->toBeTrue();

    asyncRun($api, thread: $thread, message: null)->runUntilDone();

    expect(lastSent($api, 2)['content'][1])->toBe(resultOf('toolu_api', 'exit code 1', 'failed'));
});

test('a run whose request fails leaves the outcome on the thread', function () {
    $api = new AsyncToolsApi(...upToTheWait(overloaded(), resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', ASYNC_OUTCOME);

    expect(fn () => asyncRun($api, thread: $thread, message: null)->runUntilDone())->toThrow(OverloadedException::class);

    asyncRun($api, thread: $thread, message: null)->runUntilDone();

    expect(lastSent($api, 3)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('onToolCall() sees the running result, and an eager run lists no wait among the calls it holds', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests(), waits()]), resumable('end_turn', [says('Running.')]));
    $seen = [];
    $runner = asyncRun($api, stream: true, eager: true)->onToolCall(function (array $call, array $result) use (&$seen): void {
        $seen[$call['name']] = $result['status'] ?? null;
    });

    foreach ($runner as $stream) {
        $stream->onContentBlock(fn ($block) => $block->type === 'tool_use' && $runner->deferToolCall($block));
        $stream->finalMessage();

        expect(array_column($runner->deferredToolCalls(), 'name'))->toBe(count($api->requests) === 1 ? ['run_tests'] : []);
    }

    expect($seen)->toBe(['run_tests' => 'running'])
        ->and(lastSent($api, 1)['content'])->toBe([resultOf('toolu_wait', 'No news. The wait ended after 0 seconds.'), stillRuns()]);
});

test('a call that has ended takes no more, on a run that stopped at its limit too', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests(), listsPackages()]), resumable('end_turn', [says('Done.')]), resumable('end_turn', [says('Fine.')]));
    $thread = $thread ? $api->client(fn (Factory $factory): Factory => $factory)->messages()->thread(['model' => 'claude-opus-5-6', 'max_tokens' => 1024]) : false;
    $runner = asyncRun($api, [slowTool(), packagesTool(), new WaitTool(600)], $thread, maxIterations: 1);
    $runner->runUntilDone();

    expect($runner->finish('toolu_list', 'something else'))->toBeFalse()
        ->and($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue();

    if ($thread !== false) {
        $thread->send();

        expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME), resultOf('toolu_list', 'api, web')])
            ->and($thread->finish('toolu_api', 'again'))->toBeFalse();
        $thread->send(['role' => 'user', 'content' => 'Thanks.']);
    }
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('nor does one whose result the caller has pushed', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [listsPackages()]), resumable('end_turn', [says('Done.')]));
    $runner = asyncRun($api, thread: false);

    foreach ($runner as $reply) {
        $results = $runner->generateToolResponse();

        if ($results !== null) {
            $runner->pushMessages($reply, $results);
            expect($runner->finish('toolu_list', 'something else'))->toBeFalse();
        }
    }

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_list', 'api, web')]);
});

test('an eager call that ended in a reply Claude then refused leaves nothing behind', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('refusal', [runsTests(), says('I can\'t.')]), resumable('end_turn', [says('Fine.')]));
    $thread = $thread ? asyncThread($api) : false;
    $runner = null;
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner): ToolRunning {
        $runner->finish($call->id, ASYNC_OUTCOME);

        return new ToolRunning('Started.');
    }, 'Run the test suite of one package. A run takes minutes.');
    $runner = asyncRun($api, [$tool, new WaitTool(600)], $thread, stream: true, eager: true);

    foreach ($runner as $stream) {
        $stream->finalMessage();
        // without a thread, the caller takes the run on
        $thread === false && count($api->requests) === 1 && $runner->setMessagesParams(['messages' => [['role' => 'user', 'content' => 'Something else.']]]);
    }

    $thread === false || $thread->send(['role' => 'user', 'content' => 'Something else.']);

    expect($api->histories[1])->toBe([['role' => 'user', 'content' => 'Something else.']]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('getParams() keeps the history of a caller who left the loop with a turn taken over', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [listsPackages()]));
    $runner = asyncRun($api, [packagesTool()], $thread);

    foreach ($runner as $reply) {
        $runner->pushMessages($reply, ['role' => 'user', 'content' => [resultOf('toolu_list', 'none')]]);

        break;
    }

    expect(array_slice($runner->getParams()['messages'], 2))->toBe([['role' => 'user', 'content' => [resultOf('toolu_list', 'none')]]]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('a refusal after a wait whose last call had just ended keeps what Claude had gone on from', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('refusal', []), resumable('end_turn', [says('Withheld.')]));
    $thread = asyncThread($api);
    $runner = asyncRun($api, thread: $thread);

    foreach ($runner as $reply) {
        count($api->requests) === 2 && $runner->finish('toolu_api', ASYNC_OUTCOME);
    }

    expect($thread->messages())->toHaveCount(4);
    $thread->send();
    expect(lastSent($api, 3)['content'][1]['content'])->toContain('Its output was withheld');
});

test('an outcome that was to be its call\'s first result waits again when the run that sent it is taken back', function () {
    $api = new AsyncToolsApi(
        resumable('max_tokens', [runsTests(), says('The tests')], 'token-1', cut: 3),
        resumable('tool_use', [listsPackages()]),
        resumable('refusal', []),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $tools = [slowTool(), packagesTool(), new WaitTool(600)];
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled'], 'tools' => $tools]);

    // started before the reply was cut
    foreach (asyncRun($api, $tools, $thread, stream: true, eager: true) as $stream) {
        $stream->finalMessage();
    }

    expect($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue();
    asyncRun($api, $tools, $thread, message: ['role' => 'user', 'content' => 'Something refused.'])->runUntilDone();
    $thread->send(['role' => 'user', 'content' => 'And now?']);

    expect($api->histories[3])->toHaveCount(4)
        ->and($api->histories[3][2]['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('a caller who shortens or drops earlier updates doesn\'t get them back, and one who goes back gets the outcome', function (bool $thread) {
    $list = fn (int $number): array => ['id' => "toolu_list{$number}"] + listsPackages();
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('tool_use', [$list(1)]),
        resumable('tool_use', [$list(2)]),
        resumable('tool_use', [$list(3)]),
        resumable('end_turn', [says('Done.')]),
    );
    $tools = [slowTool(), packagesTool(), new WaitTool(600)];
    $runner = asyncRun($api, $tools, $thread);

    foreach ($runner as $reply) {
        $request = count($api->requests);
        $request === 2 && $runner->progress('toolu_api', 'A long update, with the whole log so far.');

        // edits what was sent, and hands the reply back with its results as the docs show
        if ($request === 3) {
            $messages = json_decode(str_replace('A long update, with the whole log so far.', 'An update.', json_encode($runner->getParams()['messages'])), true);
            $runner->setMessagesParams(['messages' => [...$messages, ['role' => 'assistant', 'content' => $reply->toArray()['content']]]]);
        }

        // the run's own turn: ends, then the caller goes back to before the outcome
        if ($request === 4) {
            $runner->finish('toolu_api', ASYNC_OUTCOME);
        }
    }

    $sent = json_encode($api->histories[4]);

    expect(substr_count($sent, 'whole log so far'))->toBe(0)
        ->and(substr_count($sent, 'An update.'))->toBe(1)
        ->and(substr_count($sent, ASYNC_OUTCOME))->toBe(1);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('a caller who goes back to before an outcome has it sent again', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('Failed.')]), resumable('end_turn', [says('test_login failed.')]));
    $runner = asyncRun($api, thread: $thread);

    foreach ($runner as $reply) {
        count($api->requests) === 2 && $runner->finish('toolu_api', ASYNC_OUTCOME);
        // say it again, from the wait on
        count($api->requests) === 3 && $runner->setMessagesParams(['messages' => array_slice($runner->getParams()['messages'], 0, 4)]);
    }

    expect($api->requests)->toHaveCount(4)
        ->and(lastSent($api, 3)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('until that throws before any request leaves the thread the tools it was created with', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('Halfway.')])));
    $thread = waitingThread($api);
    $reworded = Tool::make('run_tests', fn (string $package): string => $package, 'Run every test of one package.');
    $run = fn () => asyncRun($api, [$reworded, new WaitTool(600, fn () => throw new RuntimeException('Down.'))], thread: $thread, message: null)->runUntilDone();

    expect($run)->toThrow(RuntimeException::class, 'Down.')
        ->and($thread->send(['role' => 'user', 'content' => 'How far is it?'])->content[0]->text)->toBe('Halfway.');
});

test('a call of code execution whose job has ended already gets its outcome as its only result', function (bool $thread) {
    $call = runsTests() + ['caller' => ['type' => 'code_execution_20250825', 'tool_id' => 'srvtoolu_1']];
    $api = new AsyncToolsApi(resumable('tool_use', [$call]), resumable('end_turn', [says('Failed.')]));
    $runner = null;
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner): ToolRunning {
        expect($runner->finish($call->id, ASYNC_OUTCOME))->toBeTrue();

        return new ToolRunning('Started.');
    });
    $runner = asyncRun($api, [$tool, new WaitTool], $thread);
    $runner->runUntilDone();

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('an outcome given while the refused run went on waits again for a call the run had answered', function () {
    $api = new AsyncToolsApi(
        resumable('max_tokens', [runsTests(), says('The tests')], 'token-1', cut: 3),
        resumable('tool_use', [listsPackages()]),
        resumable('tool_use', [['id' => 'toolu_list2'] + listsPackages()]),
        resumable('tool_use', [['id' => 'toolu_list3'] + listsPackages()]),
        resumable('refusal', []),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $tools = [slowTool(), packagesTool(), new WaitTool(600)];
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled'], 'tools' => $tools]);

    foreach (asyncRun($api, $tools, $thread, stream: true, eager: true) as $stream) {
        $stream->finalMessage();
    }

    foreach (asyncRun($api, $tools, $thread, message: ['role' => 'user', 'content' => 'Something refused.']) as $reply) {
        count($api->requests) === 2 && $thread->progress('toolu_api', '120 of 228 done. FAILED test_login');
        count($api->requests) === 3 && $thread->finish('toolu_api', 'The other 108 passed.');
    }

    $thread->send(['role' => 'user', 'content' => 'And now?']);

    // the update too, which the outcome alone doesn't repeat
    expect($api->histories[5])->toHaveCount(4)
        ->and($api->histories[5][2]['content'])->toBe([resultOf('toolu_api', "120 of 228 done. FAILED test_login\nThe other 108 passed.")]);
});

test('an outcome given after the caller left a turn taken over is in getParams()', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [listsPackages()]));
    $runner = asyncRun($api, thread: $thread);

    foreach ($runner as $reply) {
        if (count($api->requests) === 2) {
            $runner->pushMessages($reply, ['role' => 'user', 'content' => [resultOf('toolu_list', 'none')]]);

            break;
        }
    }

    expect($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and(array_slice($runner->getParams()['messages'], -1))->toBe([['role' => 'user', 'content' => [resultOf('toolu_api', ASYNC_OUTCOME), resultOf('toolu_list', 'none')]]]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('no message follows a turn a server tool paused, a refusal right after it included', function (?array $then) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    $api = new AsyncToolsApi(...array_filter([resumable('tool_use', [runsTests()]), resumable('pause_turn', [$search]), $then]));
    $runner = asyncRun($api, thread: false, maxIterations: $then === null ? 2 : null);
    $runner->runUntilDone();

    expect($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and($runner->getParams()['messages'])->toHaveCount(4)
        ->and($runner->getParams()['messages'][3]['content'])->toBe([$search]);
})->with(['paused' => [null], 'refused' => [fn (): array => resumable('refusal', [])]]);

test('an update in getParams() handed back to the run isn\'t sent twice', function (bool $thread, string|array $update) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [waits()]), resumable('end_turn', [says('Halfway.')]));
    $thread = $thread ? asyncThread($api) : false;
    $runner = asyncRun($api, thread: $thread);
    $runner->runUntilDone();
    $runner->progress('toolu_api', $update);
    $runner->setMessagesParams(fn (array $parameters): array => ['max_tokens' => 2048] + $parameters);
    $runner->finish('toolu_api', ASYNC_OUTCOME);

    // the update is in the messages, and only the outcome still to come
    expect(substr_count(json_encode($runner->getParams()['messages']), '120 of 228 done.'))->toBe(1);
})->with(['threaded' => [true], 'without a thread' => [false]])->with(['text' => ['120 of 228 done.'], 'blocks' => [[says('120 of 228 done.')]]]);

test('an outcome whose text a first result ends with is still an outcome', function (bool $thread) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('end_turn', [says('It failed.')]));
    $runner = null;
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner): ToolRunning {
        // an exit code
        $runner->finish($call->id, 1);

        return new ToolRunning('Started job 1');
    });
    $runner = asyncRun($api, [$tool, new WaitTool], $thread);

    foreach ($runner as $reply) {
        $results = $runner->generateToolResponse();
        $results === null || $runner->setMessagesParams(['messages' => [...$runner->getParams()['messages'], $reply, $results]]);
    }

    expect(lastSent($api, 1)['content'])->toBe([resultOf('toolu_api', '1')]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('an update whose text the first result ends with goes after it all the same', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('tool_use', [listsPackages()]), resumable('end_turn', [says('Running.')]));
    $runner = null;
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner): ToolRunning {
        $runner->progress($call->id, 0);

        return new ToolRunning('Started job 10');
    });
    $runner = asyncRun($api, [$tool, packagesTool(), new WaitTool], false);

    foreach ($runner as $reply) {
        $results = $runner->generateToolResponse();
        $results === null || $runner->setMessagesParams(['messages' => [...$runner->getParams()['messages'], $reply, $results]]);
    }

    expect(lastSent($api, 2)['content'])->toBe([resultOf('toolu_api', '0', 'running'), resultOf('toolu_list', 'api, web')]);
});

test('an outcome given before a run over a paused history starts waits for the turn after the pause', function (bool $thread) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    $found = ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []];
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('pause_turn', [$search]), resumable('end_turn', [$found, says('Found it.')]), resumable('end_turn', [says('test_login failed.')]));
    $first = asyncRun($api, thread: $thread, maxIterations: 2);
    $first->runUntilDone();
    $parameters = $first->getParams();
    $runner = asyncRun($api, thread: $thread, message: null, parameters: ['messages' => $parameters['messages']]);

    expect($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and($runner->runUntilDone()->content[0]->text)->toBe('test_login failed.')
        ->and($api->histories[2])->toHaveCount(4)
        ->and(lastSent($api, 3)['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('an outcome given before a run\'s first request waits again when the run is refused', function () {
    $api = new AsyncToolsApi(
        resumable('max_tokens', [runsTests(), says('The tests')], 'token-1', cut: 3),
        resumable('tool_use', [listsPackages()]),
        resumable('refusal', []),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $tools = [slowTool(), packagesTool(), new WaitTool(600)];
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled'], 'tools' => $tools]);

    foreach (asyncRun($api, $tools, $thread, stream: true, eager: true) as $stream) {
        $stream->finalMessage();
    }

    $runner = asyncRun($api, $tools, $thread, message: ['role' => 'user', 'content' => 'Something refused.']);
    expect($runner->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue();
    $runner->runUntilDone();
    $thread->send(['role' => 'user', 'content' => 'And now?']);

    expect($api->histories[3][2]['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('such an outcome refused a second time is withheld, however far the run it went with had come', function () {
    $refusal = resumable('refusal', []);
    $api = new AsyncToolsApi(
        resumable('max_tokens', [runsTests(), says('The tests')], 'token-1', cut: 3),
        $refusal,
        resumable('tool_use', [listsPackages()]),
        $refusal,
        resumable('end_turn', [says('Withheld.')]),
    );
    $tools = [slowTool(), packagesTool(), new WaitTool(600)];
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled'], 'tools' => $tools]);

    foreach (asyncRun($api, $tools, $thread, stream: true, eager: true) as $stream) {
        $stream->finalMessage();
    }

    $thread->finish('toolu_api', ASYNC_OUTCOME);
    asyncRun($api, $tools, $thread, message: ['role' => 'user', 'content' => 'Something refused.'])->runUntilDone();
    asyncRun($api, $tools, $thread, message: ['role' => 'user', 'content' => 'Something else.'])->runUntilDone();
    $thread->send(['role' => 'user', 'content' => 'And now?']);

    expect($api->histories[2][2]['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)])
        ->and($api->histories[4][2]['content'][0]['content'])->toContain('Its output was withheld');
});

test('a run over a thread built from a paused history goes on with the turn, whatever came of a call', function (Closure $came) {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    $found = ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []];
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('pause_turn', [$search]), resumable('end_turn', [$found, says('Found it.')]));
    $first = asyncRun($api, thread: false, maxIterations: 2);
    $first->runUntilDone();
    $thread = asyncThread($api, ['messages' => $first->getParams()['messages']]);
    $came($thread);

    expect(asyncRun($api, thread: $thread, message: null)->runUntilDone()->content[1]->text)->toBe('Found it.')
        ->and($api->histories[2])->toHaveCount(4);
})->with(['nothing' => [fn (): Closure => fn (): null => null], 'an update' => [fn (): Closure => fn (MessageThread $thread): bool => $thread->progress('toolu_api', '120 of 228 done.')]]);

test('a run that an outcome alone began, refused after its first turn, ends the call without it', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('tool_use', [runsTests('web')]), resumable('refusal', []), resumable('end_turn', [says('It was withheld.')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', 'something refused');

    expect(asyncRun($api, thread: $thread, message: null)->runUntilDone()->stop_reason)->toBe('refusal')
        ->and($thread->messages())->toHaveCount(4);
    $thread->send();

    expect(lastSent($api, 4)['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', 'run_tests: This tool call has finished. Its output was withheld.')]);
});
