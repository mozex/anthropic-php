<?php

declare(strict_types=1);

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Factory;
use GuzzleHttp\Psr7\Response;

dataset('threaded', ['on a thread' => [true], 'with the whole history each time' => [false]]);

test('the guide\'s conversation: the outcome answers the wait and its call in one message', function (bool $threaded) {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('test_login failed.')])));
    $thread = waitingThread($api, $threaded);

    expect($thread->runningCalls())->toBe([runsTests()])
        ->and($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and($thread->runningCalls())->toBe([])
        ->and($thread->send()->content[0]->text)->toBe('test_login failed.')
        ->and($api->histories[2])->toHaveCount(5)
        ->and($api->histories[2][4])->toBe(['role' => 'user', 'content' => [resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]])
        ->and($api->body(2)['messages'])->toHaveCount($threaded ? 1 : 5)
        // it ended: a queue that delivers twice changes nothing
        ->and($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeFalse()
        ->and($thread->progress('toolu_api', 'more'))->toBeFalse()
        ->and($thread->finish('toolu_other', 'x'))->toBeFalse();
})->with('threaded');

test('updates that wait are one result, in the newest one\'s status, and the outcome joins them', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('tool_use', [waits('toolu_wait2')]), resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);

    $thread->progress('toolu_api', 'Job 12: 60 of 228 done.');
    $thread->progress('toolu_api', 'Job 12: 120 of 228 done so far. FAILED test_login');
    $thread->send();

    expect(end($api->histories[2])['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', "Job 12: 60 of 228 done.\nJob 12: 120 of 228 done so far. FAILED test_login", 'running')])
        ->and($thread->runningCalls())->toBe([runsTests()]);

    $thread->progress('toolu_api', 'Job 12: 200 of 228 done.');
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_wait2', NEWS), resultOf('toolu_api', "Job 12: 200 of 228 done.\n".ASYNC_OUTCOME)]);
});

test('a user who writes while the tests run is told, and the wait is answered', function (bool $threaded) {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('About halfway.')])));
    $thread = waitingThread($api, $threaded);
    $thread->send(['role' => 'user', 'content' => 'How far is it?']);

    [$results, $question] = array_slice($api->histories[2], -2);

    expect($results['content'])->toHaveCount(1)
        ->and($results['content'][0]['content'])->toMatch('/^No news\. The wait ended after \d+ seconds\. '.preg_quote(REPLY_NOW, '/').'$/')
        ->and($question)->toBe(['role' => 'user', 'content' => 'How far is it?'])
        ->and($thread->runningCalls())->toBe([runsTests()]);
})->with('threaded');

test('the result goes ahead of a user\'s text, the answer to the wait saying what is left', function () {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests(), runsTests('web')]),
        resumable('tool_use', [waits()]),
        resumable('end_turn', [says('api failed.')]),
        resumable('end_turn', [says('web passed.')]),
    );
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns(), stillRuns('web')]]);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send(['role' => 'user', 'content' => 'Any news?']);
    $thread->finish('toolu_web', '12 passed');
    $thread->send();

    expect(array_slice($api->histories[2], -2))->toBe([
        ['role' => 'user', 'content' => [resultOf('toolu_wait', NEWS.' '.REPLY_NOW), resultOf('toolu_api', ASYNC_OUTCOME)]],
        ['role' => 'user', 'content' => 'Any news?'],
    ])
        // after a reply that ended the turn, the result is the whole message
        ->and(end($api->histories[3]))->toBe(['role' => 'user', 'content' => [resultOf('toolu_web', '12 passed')]]);
});

test('a wait with nothing running is answered so, beside the results the caller gives', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests(), waits()]), resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [resultOf('toolu_api', ASYNC_OUTCOME), says('And be quick.')]]);

    expect(end($api->histories[1])['content'])->toBe([resultOf('toolu_wait', 'No call is running.'), resultOf('toolu_api', ASYNC_OUTCOME), says('And be quick.')]);
});

test('a wait beside another call wasn\'t held, and one the caller answers is left alone', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests(), waits()]), resumable('tool_use', [waits('toolu_wait2')]), resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->send(['role' => 'user', 'content' => [resultOf('toolu_wait2', 'Nothing yet.')]]);

    expect(end($api->histories[1])['content'])->toBe([resultOf('toolu_wait', 'No news. The wait ended after 0 seconds.'), stillRuns()])
        ->and(end($api->histories[2])['content'])->toBe([resultOf('toolu_wait2', 'Nothing yet.')]);
});

test('finish() takes what a tool returns, and never an empty or broken result', function (mixed $result, array $sent) {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', $result);
    $thread->send();

    expect(end($api->histories[2])['content'][1])->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_api', ...$sent]);
})->with([
    'nothing' => [null, ['content' => 'The call has finished.']],
    'an array' => [['failed' => ['test_login']], ['content' => '{"failed":["test_login"]}']],
    'blocks' => [[says(ASYNC_OUTCOME)], ['content' => [says(ASYNC_OUTCOME)]]],
    'bytes that are not UTF-8' => ["227 passed \xE9", ['content' => "227 passed \u{FFFD}"]],
    'an error' => [new ToolError('exit code 1'), ['content' => 'exit code 1', 'status' => 'failed']],
    'an empty text block' => [[says(''), says(ASYNC_OUTCOME)], ['content' => [says(ASYNC_OUTCOME)]]],
    'an error without a word' => [new ToolError(''), ['content' => 'The call failed.', 'status' => 'failed']],
    'an error with an image' => [new ToolError([says('It broke:'), ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']]]), ['content' => [says('It broke:'), says('[image]')], 'status' => 'failed']],
]);

test('a tool_reference block has no place in a later result, and an empty update says nothing', function () {
    $api = new AsyncToolsApi(...upToTheWait());
    $thread = waitingThread($api);

    expect(fn () => $thread->finish('toolu_api', [['type' => 'tool_reference', 'tool_name' => 'x']]))->toThrow(InvalidArgumentException::class, 'tool_reference')
        ->and($thread->progress('toolu_api', ' '))->toBeTrue()
        ->and($thread->toArray())->not->toHaveKey('late');
});

test('the stored state keeps what waits, and when the wait began', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('About halfway.')]), resumable('end_turn', [says('test_login failed.')])));
    $thread = waitingThread($api);
    $thread->progress('toolu_api', '120 of 228 done.');
    $state = json_decode(json_encode($thread->toArray()), true);
    $state['waiting_since'] -= 42;

    expect($state['late'])->toBe(['toolu_api' => ['result' => resultOf('toolu_api', '120 of 228 done.', 'running')]]);

    $restored = asyncThread($api)->restore(json_encode(['late' => []] + $state));
    $restored->send(['role' => 'user', 'content' => 'How far is it?']);

    expect(array_slice($api->histories[2], -2)[0]['content'][0]['content'])->toStartWith('No news. The wait ended after 42 seconds.');

    $restored = $restored->restore(json_encode($restored->toArray()));
    expect($restored->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and($restored->send()->content[0]->text)->toBe('test_login failed.')
        ->and($restored->toArray())->not->toHaveKeys(['late', 'waiting_since']);
});

test('a request that fails gives the results back, in order', function () {
    $api = new AsyncToolsApi(...upToTheWait(overloaded(), resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);
    $thread->progress('toolu_api', '120 of 228 done.');

    expect(fn () => $thread->send(['role' => 'user', 'content' => 'How far is it?']))->toThrow(ErrorException::class)
        ->and($thread->messages())->toHaveCount(4);

    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', "120 of 228 done.\n".ASYNC_OUTCOME)]);
});

test('a lost thread is sent again with every result in its place', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);
    $api->lost = ['msg_2'];
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();

    expect($api->body(3)['thread'])->toBe(['type' => 'create'])
        ->and($api->body(3)['messages'])->toHaveCount(5)
        ->and($api->body(3)['messages'][2]['content'])->toBe([stillRuns()])
        ->and(end($api->body(3)['messages'])['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('an empty reply is left out, the outcome in place of the first running result', function (bool $threaded) {
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('end_turn', []), resumable('end_turn', [says('test_login failed.')]));
    $thread = asyncThread($api, threaded: $threaded);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->finish('toolu_api', 'Job 12: '.ASYNC_OUTCOME);
    $thread->send();

    expect($api->histories[2])->toHaveCount(3)
        ->and(end($api->histories[2]))->toBe(['role' => 'user', 'content' => [resultOf('toolu_api', 'Job 12: '.ASYNC_OUTCOME)]])
        ->and($api->body(2)['thread'] ?? null)->toBe($threaded ? ['type' => 'create'] : null);
})->with('threaded');

test('after an empty reply, an update joins the one before it, and none goes in a first running result', function () {
    $empty = resumable('end_turn', []);
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('end_turn', [says('Running.')]), $empty, $empty, resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->progress('toolu_api', '60 of 228 done.');
    $thread->send();
    $thread->progress('toolu_api', '120 of 228 done.');
    $thread->send();

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_api', "60 of 228 done.\n120 of 228 done.", 'running')])
        ->and($api->histories[3])->toHaveCount(5);

    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), $empty, resumable('end_turn', [says('Still running.')]), resumable('end_turn', [says('Done.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->progress('toolu_api', '60 of 228 done.');
    $thread->send(['role' => 'user', 'content' => 'How far is it?']);

    // held back until a reply comes between
    expect(array_slice($api->histories[2], -3))->toBe([['role' => 'user', 'content' => [stillRuns()]], ['role' => 'assistant', 'content' => []], ['role' => 'user', 'content' => 'How far is it?']]);

    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_api', "60 of 228 done.\n".ASYNC_OUTCOME)]);
});

test('a refusal beside a user\'s words sends the result again once, then ends its call', function () {
    $refusal = resumable('refusal', []);
    $api = new AsyncToolsApi(...upToTheWait($refusal, $refusal, resumable('end_turn', [says('Its output was withheld.')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send(['role' => 'user', 'content' => 'Something refused.']);

    expect($thread->messages())->toHaveCount(4)
        ->and($thread->toArray()['late'])->toBe(['toolu_api' => ['result' => resultOf('toolu_api', ASYNC_OUTCOME), 'refused' => true]]);

    $thread = asyncThread($api)->restore(json_encode($thread->toArray()));
    $thread->send(['role' => 'user', 'content' => 'Something else.']);
    $thread->send(['role' => 'user', 'content' => 'And now?']);

    expect(array_slice($api->histories[3], -2)[0]['content'][1])->toBe(resultOf('toolu_api', ASYNC_OUTCOME))
        ->and(array_slice($api->histories[4], -2)[0]['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', 'run_tests: This tool call has finished. Its output was withheld.')])
        ->and($thread->runningCalls())->toBe([]);
});

test('a refusal of the results alone ends the call, and drops an update', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('refusal', []), resumable('refusal', []), resumable('end_turn', [says('Its output was withheld.')])));
    $thread = waitingThread($api);
    $thread->progress('toolu_api', 'something refused');
    $thread->send();

    expect($thread->runningCalls())->toBe([runsTests()])
        ->and($thread->toArray())->not->toHaveKey('late');

    $thread->finish('toolu_api', 'something refused');
    $thread->send();
    $thread->send();

    expect(end($api->histories[4])['content'][1])->toBe(resultOf('toolu_api', 'run_tests: This tool call has finished. Its output was withheld.'));
});

test('output that never matched its schema costs the result nothing', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('schema_enforcement_failed', []), resumable('end_turn', [says('{}')])));
    $thread = waitingThread($api);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();
    $thread->send();

    expect(json_encode($api->histories[3]))->toBe(str_replace('"input":{}', '"input":[]', json_encode($api->histories[2])));
});

test('a fork before a result still gets it, one after it doesn\'t again', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('test_login failed.')]), resumable('end_turn', [says('It failed.')])));
    $thread = waitingThread($api);
    $waiting = $thread->fork();
    $thread->finish('toolu_api', ASYNC_OUTCOME);

    // a fork made before is a conversation of its own
    expect($waiting->runningCalls())->toBe([runsTests()]);

    $thread->send();
    $before = $thread->fork(4);

    expect($thread->fork()->runningCalls())->toBe([])
        ->and($before->runningCalls())->toBe([]);

    $before->send();

    expect(end($api->histories[3])['content'][1])->toBe(resultOf('toolu_api', ASYNC_OUTCOME));
});

test('a stream takes the results, keeps them when it fails, and gets those that come while it runs', function () {
    $api = new AsyncToolsApi(...upToTheWait(overloaded(), resumable('end_turn', [says('Halfway.')]), resumable('end_turn', [says('Done.')])));
    $thread = waitingThread($api);
    $thread->progress('toolu_api', '120 of 228 done.');

    expect(fn () => $thread->sendStream())->toThrow(ErrorException::class);

    $stream = $thread->sendStream();
    expect($thread->finish('toolu_api', ASYNC_OUTCOME))->toBeTrue()
        ->and($thread->finish('toolu_api', 'again'))->toBeFalse();
    $stream->finalMessage();
    $thread->sendStream()->finalMessage();

    expect(end($api->histories[3])['content'][1])->toBe(resultOf('toolu_api', '120 of 228 done.', 'running'))
        ->and(end($api->histories[4])['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('parameters() hold what waits, so a thread rebuilt from them loses nothing', function () {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('test_login failed.')])));
    $thread = waitingThread($api);
    $before = $thread->toArray();

    // nothing to send: the wait stays Claude's last word
    expect($thread->parameters()['messages'])->toHaveCount(4);

    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $parameters = $thread->parameters();
    $thread->finish('toolu_api', 'again');

    expect($parameters['messages'][4]['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)])
        ->and(array_diff_key($thread->toArray(), ['late' => true]))->toEqual($before);

    asyncThread($api, $parameters)->send();
    expect($api->histories[2])->toEqual($parameters['messages']);
});

test('a paused turn goes on before its results are sent', function () {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('max_tokens', [says('One moment.'), says('The tests are running, and')], 'token-1', cut: 10),
        resumable('end_turn', [says('The tests are running, and I wait.')], replayed: 10),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled']]);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->finish('toolu_api', ASYNC_OUTCOME);

    expect($thread->isPaused())->toBeTrue();
    $thread->send();
    expect($api->body(2)['messages'])->toBe([]);
    $thread->send();

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('a message after a cut turn answers its wait as a wait, and a call that ended since by its outcome', function () {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('max_tokens', [waits(), runsTests('web'), says('The tests are')], 'token-1', cut: 5),
        resumable('end_turn', [says('Fine.')]),
    );
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled']]);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    // a run started it before the reply was cut
    expect($thread->finish('toolu_web', '12 passed'))->toBeTrue();
    $thread->send(['role' => 'user', 'content' => 'Never mind.']);

    expect(array_slice($api->histories[2], -2))->toBe([
        ['role' => 'user', 'content' => [resultOf('toolu_wait', 'No news. The wait ended after 0 seconds. '.REPLY_NOW), resultOf('toolu_web', '12 passed')]],
        ['role' => 'user', 'content' => 'Never mind.'],
    ]);
});

test('a wait in an earlier part of a turn is answered when its last part is left out', function () {
    $search = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']];
    // to the end of the server tool's call
    $broken = explode('event: content_block_start'."\n".'data: {"type":"content_block_start","index":1', resumableEvents(9, resumable('end_turn', [$search, says('Found.')])))[0];
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('max_tokens', [waits(), says('The tests')], 'token-1', cut: 3),
        new Response(200, ['Content-Type' => 'text/event-stream'], $broken),
        resumable('end_turn', [says('test_login failed.')]),
    );
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled']]);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);

    foreach ($thread->sendStream() as $event) {
        // to where it breaks off
    }

    expect($thread->messages())->toHaveCount(5);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send(['role' => 'user', 'content' => 'Any news?']);

    expect(array_slice($api->histories[3], -2)[0]['content'])->toBe([resultOf('toolu_wait', NEWS), resultOf('toolu_api', ASYNC_OUTCOME)]);
});

test('a message that fails leaves a turn paused in its first block paused, and what waits waiting', function () {
    $api = new AsyncToolsApi(
        resumable('tool_use', [runsTests()]),
        resumable('max_tokens', [says('The tests')], 'token-1', cut: 0),
        overloaded(),
        resumable('end_turn', [says('The tests are running.')]),
    );
    $thread = asyncThread($api, ['resumption' => ['type' => 'enabled']]);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $messages = $thread->messages();

    expect($thread->isPaused())->toBeTrue()
        ->and(fn () => $thread->send(['role' => 'user', 'content' => 'Any news?']))->toThrow(ErrorException::class)
        ->and($thread->isPaused())->toBeTrue()
        ->and($thread->messages())->toEqual($messages);

    $thread->send();

    expect($api->body(3)['resumption']['token'])->toBe('token-1');
});

test('a tool of your own named wait leaves no trace in the stored state', function () {
    $api = new AsyncToolsApi(resumable('tool_use', [waits()]));
    $thread = $api->client(fn (Factory $factory): Factory => $factory)->messages()->thread(['model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'tools' => [['name' => 'wait', 'input_schema' => ['type' => 'object']]]]);
    $thread->send(ASYNC_TASK);

    expect($thread->toArray())->not->toHaveKeys(['waiting_since', 'late']);
});

test('a result put in the place of another keeps its cache breakpoint', function () {
    $breakpoint = ['cache_control' => ['type' => 'ephemeral']];
    $api = new AsyncToolsApi(resumable('tool_use', [runsTests()]), resumable('end_turn', []), resumable('end_turn', [says('test_login failed.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns() + $breakpoint]]);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $thread->send();

    expect(end($api->histories[2])['content'])->toBe([resultOf('toolu_api', ASYNC_OUTCOME) + $breakpoint]);
});

test('a call whose ID is all digits is one like any other', function () {
    $call = ['id' => '12345'] + runsTests();
    $api = new AsyncToolsApi(resumable('tool_use', [$call]), resumable('tool_use', [waits()]), resumable('refusal', []), resumable('end_turn', [says('Withheld.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [['tool_use_id' => '12345'] + stillRuns()]]);

    expect($thread->finish('12345', ASYNC_OUTCOME))->toBeTrue();
    $thread->send();
    $thread->send();

    expect(end($api->histories[3])['content'][1])->toBe(['type' => 'tool_result', 'tool_use_id' => '12345', 'content' => 'run_tests: This tool call has finished. Its output was withheld.']);
});

test('updates of such a call that come while a stream is dropped join the ones it had taken', function () {
    $call = ['id' => '12345'] + runsTests();
    $api = new AsyncToolsApi(resumable('tool_use', [$call]), resumable('end_turn', [says('Running.')]), resumable('end_turn', [says('Halfway.')]), resumable('end_turn', [says('Halfway.')]));
    $thread = asyncThread($api);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [['tool_use_id' => '12345'] + stillRuns()]]);
    $thread->progress('12345', '60 of 228 done.');
    $stream = $thread->sendStream();
    $thread->progress('12345', '120 of 228 done.');
    $stream->close();
    $thread->send();

    expect(end($api->histories[3])['content'][0]['content'])->toBe("60 of 228 done.\n120 of 228 done.");
});

test('a fork between a call and its result has it answered anew, with a job of its own', function (bool $sent) {
    $api = new AsyncToolsApi(...upToTheWait(resumable('end_turn', [says('Failed.')]), resumable('end_turn', [says('Running again.')]), resumable('end_turn', [says('Passed.')])));
    $thread = waitingThread($api);
    // one more turn, so the requests below are the same ones either way
    $sent || $thread->send(['role' => 'user', 'content' => 'How far is it?']);
    $thread->finish('toolu_api', ASYNC_OUTCOME);
    $sent && $thread->send();
    $fork = $thread->fork(2);
    $fork->send(['role' => 'user', 'content' => [resultOf('toolu_api', 'Started job 2 after the fix.', 'running')]]);

    expect(end($api->histories[3])['content'])->toBe([resultOf('toolu_api', 'Started job 2 after the fix.', 'running')])
        ->and($fork->finish('toolu_api', 'All passed.'))->toBeTrue();
    $fork->send();
    expect(end($api->histories[4])['content'])->toBe([resultOf('toolu_api', 'All passed.')]);
})->with(['its outcome sent' => [true], 'its outcome waiting' => [false]]);
