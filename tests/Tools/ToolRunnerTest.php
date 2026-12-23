<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Tool;

test('the runner answers parallel calls in one message and stops at a reply without calls, on a thread', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);

    $final = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()])->runUntilDone();
    [$first, $second] = runnerSent($fake);

    expect($final->content[0]->text)->toBe('It is 20°C and sunny in Paris, and 15 + 27 is 42.')
        ->and($first['thread'])->toBe(['type' => 'create'])
        ->and(array_column($first['tools'], 'name'))->toBe(['get_weather', 'calculate_sum'])
        ->and($second['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and($second['messages'])->toBe([['role' => 'user', 'content' => [
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '{"temperature":"20°C","condition":"Sunny"}'],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '42'],
        ]]]);
});

test('without a thread, every request sends the whole history, the reply replayed as it came', function () {
    $fake = new ClientFake([runnerReply([Blocks::thinking('I need the weather and a sum.'), ...runnerCalls()->toArray()['content']]), runnerAnswer()]);

    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false);
    $replies = iterator_to_array($runner, false);
    $second = runnerSent($fake)[1];

    expect($replies)->toHaveCount(2)
        ->and($second)->not->toHaveKey('thread')
        ->and(array_column($second['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        // the reply goes as its assistant turn, never the response object, and thinking verbatim, signature and all
        ->and($second['messages'][1])->toBeArray()
        ->and(json_encode($second['messages'][1]['content'][0]))->toBe(json_encode(Blocks::thinking('I need the weather and a sum.')))
        ->and($runner->getParams()['messages'])->toHaveCount(4);
});

test('a tool that throws answers with is_error and its message, and onToolCall() sees every call', function () {
    $seen = [];
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $failing = Tool::make('get_weather', fn (string $location): string => throw new RuntimeException('the weather service is down'));
    $refusing = Tool::make('calculate_sum', fn (float $a, float $b): string => throw new ToolError('Rate limit exceeded. Retry after 60 seconds.'));

    $fake->messages()->toolRunner(runnerParameters(), [$failing, $refusing])
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$seen): void {
            $seen[] = [$call['name'], $result['content'], $error?->getMessage()];
        })
        ->runUntilDone();

    expect($seen)->toBe([
        ['get_weather', 'Error: the weather service is down', 'the weather service is down'],
        ['calculate_sum', 'Rate limit exceeded. Retry after 60 seconds.', null],
    ])->and(runnerSent($fake)[1]['messages'][0]['content'][0]['is_error'])->toBeTrue();
});

test('an engine error answers without the file PHP names, and onToolCall() gets it whole', function () {
    $seen = null;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $typed = fn (int $degrees): string => "{$degrees}°C";
    $weather = Tool::make('get_weather', fn (string $location): string => $typed($location));
    $sum = Tool::make('calculate_sum', fn (float $a, float $b): string => $typed());

    $fake->messages()->toolRunner(runnerParameters(), [$weather, $sum])
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$seen): void {
            $seen ??= $error;
        })
        ->runUntilDone();
    $results = runnerSent($fake)[1]['messages'][0]['content'];

    expect($results[0]['content'])->toContain('Argument #1 ($degrees) must be of type int, string given')
        ->and($results[1]['content'])->toContain('Too few arguments')->toContain('0 passed and exactly 1 expected')
        ->and($results[0]['content'].$results[1]['content'])->not->toContain('.php')->not->toContain('on line')
        ->and($seen)->toBeInstanceOf(TypeError::class)
        ->and($seen->getMessage())->toContain('.php on line');
});

test('a run over a thread the API paused goes on with that turn first', function () {
    // composed: the stop reasons page's pause_turn, after a web search
    $fake = new ClientFake([runnerReply([Blocks::serverToolUse(), Blocks::text('Let me search for that.')], 'pause_turn'), runnerAnswer(), runnerCompaction()]);
    $thread = $fake->messages()->thread(runnerParameters());
    $thread->send();

    $runner = $fake->messages()->toolRunner([], [], thread: $thread);
    $runner->addTools(runnerSum());
    $runner->compactBeforeNextTurn();
    $runner->runUntilDone();
    [, $resumed, $compaction] = runnerSent($fake);

    expect($resumed['messages'])->toBe([])
        ->and($resumed['thread']['type'])->toBe('continue')
        ->and($resumed)->not->toHaveKey('compaction')
        ->and($compaction['compaction'])->toBe(['type' => 'summarize']);
});

/**
 * A `get_weather` whose call pushes a message onto its own runner, given once it's built.
 */
function pushingWeather(?object &$runner): Tool
{
    return Tool::make('get_weather', function (string $location) use (&$runner): string {
        $runner->pushMessages(['role' => 'user', 'content' => 'The forecast is attached.']);

        return '15 degrees';
    });
}

test('what a tool or its callback pushes goes after the turn\'s results, and never takes the turn over', function (bool $thread, bool $stream, bool $eager) {
    $queue = [runnerCalls(), runnerAnswer()];
    $fake = new ClientFake($stream ? array_map(CreateStreamedResponse::fake(...), $queue) : $queue);
    $runner = null;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: $thread, stream: $stream, runToolsEagerly: $eager)
        ->onToolCall(function (array $call) use (&$runner): void {
            if ($call['name'] === 'calculate_sum') {
                $runner->pushMessages(['role' => 'user', 'content' => 'And the sum was logged.']);
            }
        });
    $runner->runUntilDone();

    $messages = array_slice(runnerSent($fake)[1]['messages'], -3);

    expect(array_column($messages[0]['content'], 'tool_use_id'))->toBe(['toolu_01A09q90qw90lq917835lq9', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'])
        ->and(array_column(array_slice($messages, 1), 'content'))->toBe(['The forecast is attached.', 'And the sum was logged.'])
        ->and($runner->getParams()['messages'])->toHaveCount(6);
})->with([
    'without a thread' => [false, false, false],
    'on a thread' => [true, false, false],
    'streamed' => [true, true, false],
    'eager' => [true, true, true],
    'eager, without a thread' => [false, true, true],
]);

test('a push waits while only results may follow the turn, and so does a tool change', function (array $block, array $after, bool $thread) {
    $runner = null;
    // composed: the programmatic tool calling page's call, or the handle tool calls page's turn with a server tool still running
    $first = runnerReply([$block, [...Blocks::toolUse('get_weather', ['location' => 'Paris']), ...$after]]);
    $second = runnerReply([['type' => 'web_search_tool_result', 'tool_use_id' => $block['id'], 'content' => []], Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27], 'toolu_01A09q90qw90lq917835lq9')], id: 'msg_011CgZT9zeQfqX2AGTJXoTEF');
    $fake = new ClientFake([$first, $second, runnerAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->id === 'msg_011CgZT9wyRuVTS1vFiVBniU') {
            $runner->removeTools('get_time');
        }
    }

    [, $results, $later] = runnerSent($fake);

    expect(end($results['messages'])['content'][0]['type'])->toBe('tool_result')
        ->and(array_column(array_slice($later['messages'], -3), 'role'))->toBe(['user', 'user', 'system'])
        ->and(array_slice($later['messages'], -2)[0]['content'])->toBe('The forecast is attached.');
})->with([
    'a server tool still running' => [Blocks::serverToolUse(), []],
    'a call from code execution' => [Blocks::serverToolUse(['code' => 'print(1)'], 'code_execution'), ['caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB']]],
])->with([true, false]);

test('a push made for results the caller sends goes after them, one whose results are never sent nowhere', function () {
    $runner = null;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: false);

    foreach ($runner as $reply) {
        $results = $runner->generateToolResponse();

        if ($results !== null) {
            $runner->pushMessages($reply, $results, ['role' => 'user', 'content' => 'Also be brief.']);
        }
    }

    expect(array_column(array_slice(runnerSent($fake)[1]['messages'], 3), 'content'))->toBe(['Also be brief.', 'The forecast is attached.']);

    // taken over without its results
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: false);

    foreach ($runner as $reply) {
        if ($runner->generateToolResponse() !== null) {
            $runner->pushMessages(['role' => 'user', 'content' => 'Never mind.']);
        }
    }

    expect(runnerSent($fake)[1]['messages'])->toHaveCount(2)
        ->and(runnerSent($fake)[1]['messages'][1]['content'])->toBe('Never mind.');
});

test('a push still waiting as the run ends stays in the history, after the last reply', function (bool $leaves) {
    $runner = null;
    // composed: the programmatic tool calling page's call, answered at once
    $call = [...Blocks::toolUse('get_weather', ['location' => 'Paris']), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB']];
    $fake = new ClientFake([runnerReply([Blocks::serverToolUse(['code' => 'print(1)'], 'code_execution'), $call]), runnerAnswer()]);
    $thread = $fake->messages()->thread(runnerParameters());
    $runner = $fake->messages()->toolRunner([], [pushingWeather($runner)], thread: $thread);

    foreach ($runner as $reply) {
        if ($leaves && $reply->stop_reason === 'end_turn') {
            break;
        }
    }

    expect($thread->messages())->toHaveCount(5)
        ->and($thread->messages()[4]['content'])->toBe('The forecast is attached.');

    // stopped where only results can follow, it has no place
    $fake = new ClientFake([runnerReply([Blocks::serverToolUse(['code' => 'print(1)'], 'code_execution'), $call])]);
    $thread = $fake->messages()->thread(runnerParameters());
    $runner = $fake->messages()->toolRunner([], [pushingWeather($runner)], maxIterations: 1, thread: $thread);
    $runner->runUntilDone();

    expect($thread->messages())->toHaveCount(3)
        ->and($thread->messages()[2]['content'][0]['type'])->toBe('tool_result');
})->with(['read to its end' => false, 'left at the last reply' => true]);

test('what a refused model\'s call pushed goes nowhere, though the fallback model\'s results go', function () {
    $runner = null;
    // composed: the client-side fallback page's boundary between two calls, the first started early
    $reply = runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'), Blocks::text('One moment.'), ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']], Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27])]);
    $fake = new ClientFake([CreateStreamedResponse::fake($reply), CreateStreamedResponse::fake(runnerAnswer())]);
    $ran = [];
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: false, stream: true, runToolsEagerly: true)
        ->onToolCall(function (array $call) use (&$ran): void {
            $ran[] = $call['name'];
        });
    $runner->runUntilDone();

    expect($ran)->toBe(['get_weather', 'calculate_sum'])
        ->and(array_column(runnerSent($fake)[1]['messages'], 'role'))->toBe(['user', 'assistant', 'user']);
});

test('a tool that replaces the messages as it runs takes the turn over, its results left out', function (bool $thread, bool $stream, bool $eager) {
    $runner = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner): string {
        $runner->setMessagesParams(['messages' => [['role' => 'user', 'content' => 'And again']]]);

        return '15 degrees';
    });
    $queue = [runnerCalls(), runnerAnswer()];
    $fake = new ClientFake($stream ? array_map(CreateStreamedResponse::fake(...), $queue) : $queue);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], thread: $thread, stream: $stream, runToolsEagerly: $eager);
    $runner->runUntilDone();

    expect(runnerSent($fake)[1]['messages'])->toBe([['role' => 'user', 'content' => 'And again']]);
})->with(['without a thread' => [false, false, false], 'on a thread' => [true, false, false], 'eager' => [true, true, true]]);

test('a tool that shortens the history as it runs, or adds to it, still has its turn\'s results sent', function (bool $adds, bool $thread, bool $stream) {
    $runner = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner, $adds): string {
        $runner->setMessagesParams(function (array $parameters) use ($adds): array {
            $parameters['messages'][0]['content'] = 'Weather in Paris, and a sum.';

            return $adds ? [...$parameters, 'messages' => [...$parameters['messages'], ['role' => 'user', 'content' => 'Be brief.']]] : $parameters;
        });

        return '15 degrees';
    });
    $queue = [runnerCalls(), runnerAnswer()];
    $fake = new ClientFake($stream ? array_map(CreateStreamedResponse::fake(...), $queue) : $queue);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], thread: $thread, stream: $stream);
    $runner->runUntilDone();
    $sent = runnerSent($fake)[1]['messages'];

    // the results right after the calls, ahead of what the tool added
    expect(array_column($sent, 'role'))->toBe(['user', 'assistant', 'user', ...($adds ? ['user'] : [])])
        ->and($sent[0]['content'])->toBe('Weather in Paris, and a sum.')
        ->and(array_column($sent[2]['content'], 'content'))->toBe(['15 degrees', '42'])
        ->and($sent[3]['content'] ?? 'Be brief.')->toBe('Be brief.');
})->with(['shortens' => false, 'adds too' => true])->with([true, false])->with([true, false]);

test('a tool that adds a message to the parameters keeps the thread, its results ahead of the message', function () {
    $runner = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner): string {
        $runner->setMessagesParams(fn (array $parameters): array => [...$parameters, 'messages' => [...$parameters['messages'], ['role' => 'user', 'content' => 'Be brief.']]]);

        return '15 degrees';
    });
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()]);
    $runner->runUntilDone();

    expect(runnerSent($fake)[1]['thread']['type'])->toBe('continue')
        ->and(array_column(runnerSent($fake)[1]['messages'][0]['content'], 'type'))->toBe(['tool_result', 'tool_result'])
        ->and(runnerSent($fake)[1]['messages'][1]['content'])->toBe('Be brief.');
});

test('results go after their calls, though a tool added a whole exchange as it ran', function (Closure $add, bool $thread) {
    $runner = null;
    $own = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner, &$own, $add): string {
        $add($runner, $own, [['role' => 'user', 'content' => 'What time is it?'], ['role' => 'assistant', 'content' => 'Noon.'], ['role' => 'user', 'content' => 'Thanks.']]);

        return '15 degrees';
    });
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $own = $thread ? $fake->messages()->thread() : null;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], thread: $own ?? false);
    $runner->runUntilDone();
    $sent = array_slice(runnerSent($fake)[1]['messages'], -4);

    expect(array_column($sent[0]['content'], 'type'))->toBe(['tool_result', 'tool_result'])
        ->and(array_column(array_slice($sent, 1), 'content'))->toBe(['What time is it?', 'Noon.', 'Thanks.']);
})->with([
    'appended to the thread' => [fn ($runner, $own, array $messages) => $own->append(...$messages), true],
    'added to the parameters' => [fn ($runner, $own, array $messages) => $runner->setMessagesParams(fn (array $parameters): array => [...$parameters, 'messages' => [...$parameters['messages'], ...$messages]]), true],
    'added to the parameters, without a thread' => [fn ($runner, $own, array $messages) => $runner->setMessagesParams(fn (array $parameters): array => [...$parameters, 'messages' => [...$parameters['messages'], ...$messages]]), false],
]);

test('a result the thread\'s holder gave stands, and what its call pushed follows it', function () {
    $runner = null;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $thread = $fake->messages()->thread();
    $runner = $fake->messages()->toolRunner(runnerParameters(), [pushingWeather($runner), runnerSum()], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $thread->append(['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => 'from the cache']]]);
        }
    }

    $sent = runnerSent($fake)[1]['messages'];

    expect(array_column($sent[0]['content'], 'content'))->toBe(['42'])
        ->and(array_column($sent[1]['content'], 'content'))->toBe(['from the cache'])
        ->and($sent[2]['content'])->toBe('The forecast is attached.');
});

test('a reply the caller pushes keeps its response in the thread\'s state', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $thread = $fake->messages()->thread();
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $runner->pushMessages(['role' => 'user', 'content' => 'In Celsius, please.'], $reply);
        }
    }

    $stored = array_values(array_filter($thread->toArray()['messages'], fn (array $message): bool => $message['role'] === 'assistant'));

    expect($stored[0]['response']['id'] ?? null)->toBe('msg_011CgZT9wyRuVTS1vFiVBniU');
});

test('a caller who pushes the reply after its tool replaced the messages has the results sent', function () {
    $runner = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner): string {
        $runner->setMessagesParams(['messages' => [['role' => 'user', 'content' => 'And again']]]);

        return '15 degrees';
    });
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], thread: false);

    foreach ($runner as $reply) {
        if ($runner->generateToolResponse() !== null) {
            $runner->pushMessages($reply);
        }
    }

    $sent = runnerSent($fake)[1]['messages'];

    expect(array_column($sent, 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($sent[2]['content'])->toHaveCount(2);
});

test('a compaction due after a reply cut off on a server tool isn\'t sent without a thread', function () {
    // composed: the stop reasons page's max_tokens, with a web search that never ran
    $fake = new ClientFake([runnerReply([Blocks::text('Let me search.'), Blocks::serverToolUse()], 'max_tokens')]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [], thread: false);

    foreach ($runner as $reply) {
        $runner->compactBeforeNextTurn();
    }

    expect($fake->sent(Messages::class))->toHaveCount(1);
});

test('a call Claude makes in place of a summary never runs', function (bool $stream) {
    $runs = 0;
    $weather = Tool::make('get_weather', function (string $location) use (&$runs): string {
        $runs++;

        return '15 degrees';
    });
    // the compaction on demand page: "The model called a tool instead of writing the summary"
    $queue = [runnerCalls(), runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01WkoTUvSHDzTBu2xnGk8Ep8')], id: 'msg_01XFDUDYJgAACzvnptvVoYEL'), runnerAnswer()];
    $fake = new ClientFake($stream ? array_map(CreateStreamedResponse::fake(...), $queue) : $queue);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], stream: $stream);
    $answers = [];

    foreach ($runner as $turn => $reply) {
        if ($turn === 0) {
            $runner->compactBeforeNextTurn();
        }

        $answers[] = $runner->generateToolResponse() !== null;
    }

    expect($answers)->toBe([true, false, false])
        ->and($runs)->toBe(1)
        // no summary, so the conversation goes on as it was
        ->and(runnerSent($fake)[2]['messages'][0]['content'][0]['type'])->toBe('tool_result');
})->with([false, true]);

test('a compaction waits while the turn takes its results alone, since the API compacts no unfinished one', function () {
    // composed: the programmatic tool calling page's call
    $call = [...Blocks::toolUse('get_weather', ['location' => 'Paris']), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB']];
    $second = runnerReply([['type' => 'code_execution_tool_result', 'tool_use_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB', 'content' => []], Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27])], id: 'msg_011CgZT9zeQfqX2AGTJXoTEF');
    $fake = new ClientFake([runnerReply([Blocks::serverToolUse(['code' => 'print(1)'], 'code_execution'), $call]), $second, runnerCompaction(), runnerAnswer('msg_018gCsTGsXkYJVqYPxTgDHBU')]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()]);

    foreach ($runner as $turn => $reply) {
        if ($turn === 0) {
            $runner->compactBeforeNextTurn();
        }
    }

    expect(array_map(fn (array $sent): bool => isset($sent['compaction']), runnerSent($fake)))->toBe([false, false, true, false]);
});

test('a refused run that had compacted gives the thread back its thread', function () {
    $fake = new ClientFake([threadReply(), runnerCalls(), runnerCompaction(), runnerReply([], 'refusal', 'msg_011CgZT9zeQfqX2AGTJXoTEF'), runnerAnswer('msg_018gCsTGsXkYJVqYPxTgDHBU')]);
    $thread = $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'tools' => [runnerWeather(), runnerSum()]]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $runner = $fake->messages()->toolRunner(['messages' => runnerParameters()['messages']], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $runner->compactBeforeNextTurn();
        }
    }

    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(runnerSent($fake)[4]['thread'])->toBe(['type' => 'create'])
        ->and(array_column(runnerSent($fake)[4]['messages'], 'content')[2])->toBe('And again');
});

test('a run stopped at its results by max_iterations keeps what a tool pushed, for the thread\'s next turn', function () {
    $runner = null;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $thread = $fake->messages()->thread(runnerParameters());
    $runner = $fake->messages()->toolRunner([], [pushingWeather($runner), runnerSum()], maxIterations: 1, thread: $thread);
    $runner->runUntilDone();
    $thread->send();

    expect(array_column(runnerSent($fake)[1]['messages'], 'content')[1])->toBe('The forecast is attached.');
});

test('a tool that changes a field as it runs changes later requests alone', function (bool $eager, Closure $change) {
    $runner = null;
    $runs = 0;
    $weather = Tool::make('get_weather', function (string $location) use (&$runner, &$runs, $change): string {
        $runs++;
        $change($runner);

        return '15 degrees';
    });
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], maxIterations: 3, stream: true, runToolsEagerly: $eager);
    $runner->runUntilDone();

    expect($runs)->toBe(1)
        ->and(runnerSent($fake))->toHaveCount(2)
        ->and(runnerSent($fake)[1]['max_tokens'])->toBe(2048)
        ->and(runnerSent($fake)[1]['messages'][0]['content'])->toHaveCount(2);
})->with(['eager' => true, 'after the reply' => false])->with([
    'an array' => [fn ($runner) => $runner->setMessagesParams(['max_tokens' => 2048])],
    'a closure' => [fn ($runner) => $runner->setMessagesParams(fn (array $parameters): array => [...$parameters, 'max_tokens' => 2048])],
]);

test('a reply cut short never has its calls run, by generateToolResponse() or as a copy the caller pushes', function (string $stopReason, bool $thread) {
    $runs = 0;
    $weather = Tool::make('get_weather', function (string $location) use (&$runs): string {
        $runs++;

        return '15 degrees';
    });
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'])], $stopReason), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$weather], thread: $thread);
    $answers = [];

    foreach ($runner as $reply) {
        $answers[] = $runner->generateToolResponse();

        if ($reply->stop_reason === $stopReason) {
            $runner->pushMessages(['role' => 'assistant', 'content' => $reply->toArray()['content']]);
        }
    }

    expect($answers)->toBe([null, null])->and($runs)->toBe(0);
})->with(['max_tokens', 'model_context_window_exceeded', 'stop_sequence', 'refusal'])->with([true, false]);

test('a run over a thread of your own that ends refused leaves the thread as it was', function (bool $stream, bool $leaves) {
    $fakes = [threadReply(), runnerCalls(), runnerReply([Blocks::text('I can\'t')], 'refusal', 'msg_011CgZT9zeQfqX2AGTJXoTEF'), runnerAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')];
    $fake = new ClientFake([$fakes[0], ...($stream ? array_map(CreateStreamedResponse::fake(...), array_slice($fakes, 1, 2)) : array_slice($fakes, 1, 2)), $fakes[3]]);
    $thread = $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'tools' => [runnerWeather(), runnerSum()]]);
    $thread->send(['role' => 'user', 'content' => 'Hello']);
    $before = $thread->messages();

    $runner = $fake->messages()->toolRunner(['messages' => runnerParameters()['messages'], 'max_tokens' => 2048], thread: $thread, stream: $stream);

    foreach ($runner as $item) {
        if ($stream && $leaves) {
            foreach ($item as $event) {
                if ($event->type === 'message_delta' && $event->delta->stop_reason === 'refusal') {
                    break 2;
                }
            }
        } elseif (! $stream && $leaves && $item->stop_reason === 'refusal') {
            break;
        }
    }

    expect($thread->messages())->toBe($before)
        ->and($thread->parameters()['max_tokens'])->toBe(1024)
        ->and($thread->previousMessageId())->toBeNull();

    $thread->send(['role' => 'user', 'content' => 'And again']);

    expect(array_column(runnerSent($fake)[3]['messages'], 'content')[2])->toBe('And again');
})->with(['read to the end' => [false, false], 'left at the refusal' => [false, true], 'streamed' => [true, false], 'streamed, left at the refusal' => [true, true]]);

test('a refused run isn\'t taken back once the caller took the turn over, nor for a refused compaction', function (?int $maxIterations, int $count) {
    $refused = runnerReply([], 'refusal');
    $fake = new ClientFake([$refused, runnerAnswer()]);
    $thread = $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024]);
    $runner = $fake->messages()->toolRunner(['messages' => runnerParameters()['messages']], [], maxIterations: $maxIterations, thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'refusal') {
            $runner->setMessagesParams(['messages' => [['role' => 'user', 'content' => 'And again']]]);
        }
    }

    expect($thread->messages())->toHaveCount($count)
        ->and($thread->messages()[0]['content'])->toBe('And again');

    // composed: the threshold compaction page: "`refusal` if safeguards blocked the summary", its block's content null
    $fake = new ClientFake([runnerCalls(), runnerAnswer(), runnerReply([['type' => 'compaction', 'content' => null]], 'refusal', 'msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $thread = $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024]);
    $runner = $fake->messages()->toolRunner(['messages' => runnerParameters()['messages']], [runnerWeather(), runnerSum()], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'end_turn') {
            $runner->compactBeforeNextTurn();
        }
    }

    expect($thread->messages())->toHaveCount(4)
        ->and($thread->isThreading())->toBeTrue()
        ->and($thread->previousMessageId())->toBe('msg_011CgZT9zeQfqX2AGTJXoTEF');
})->with(['the run goes on' => [null, 2], 'the run stops there' => [1, 1]]);

test('a compaction due after a refused run is skipped when nothing is left to compact', function () {
    $fake = new ClientFake([runnerReply([], 'refusal')]);
    $thread = $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024]);
    $runner = $fake->messages()->toolRunner(['messages' => runnerParameters()['messages']], [], thread: $thread);

    foreach ($runner as $reply) {
        $runner->compactBeforeNextTurn();
    }

    expect($fake->sent(Messages::class))->toHaveCount(1)->and($thread->messages())->toBe([]);
});

test('system or tools changed before the first turn of a run ends stops the run, rather than being dropped', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], stream: true);

    expect(function () use ($runner): void {
        foreach ($runner as $stream) {
            $runner->setMessagesParams(['tools' => [runnerWeather(), runnerSum()]]);
        }
    })->toThrow(LogicException::class, 'A thread keeps the `tools`')
        ->and($fake->sent(Messages::class))->toHaveCount(1);
});

test('a call to a tool the runner has not, or a toolset member, answers with is_error, echoing the toolset', function () {
    // composed: a call to an unknown tool, and the browser toolset member the computer and browser page names
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_time', [], 'toolu_01A09q90qw90lq917835lq9'), [...Blocks::toolUse('navigate', ['url' => 'https://example.com']), 'toolset_name' => 'browser']]), runnerAnswer()]);

    $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()])->runUntilDone();

    expect(runnerSent($fake)[1]['messages'][0]['content'])->toBe([
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => "Error: Tool 'get_time' not found", 'is_error' => true],
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => "Error: Toolset 'browser' member 'navigate' not found", 'is_error' => true, 'toolset_name' => 'browser'],
    ]);
});

test('a paused turn goes back as it is, with no messages on a thread, and a server tool call is never run', function () {
    // composed: the stop reasons page's pause_turn, after a web search
    $paused = runnerReply([Blocks::serverToolUse(), Blocks::text('Let me search for that.')], 'pause_turn');
    $fake = new ClientFake([$paused, runnerAnswer()]);

    $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()])->runUntilDone();

    expect(runnerSent($fake)[1]['messages'])->toBe([])
        ->and(runnerSent($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU']);

    $unthreaded = new ClientFake([$paused, runnerAnswer()]);
    $unthreaded->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false)->runUntilDone();

    expect(array_column(runnerSent($unthreaded)[1]['messages'], 'role'))->toBe(['user', 'assistant']);
});

test('a server tool call beside the tools\' own gets no answer', function (bool $thread) {
    // composed: the handle tool calls page's reply with "both a client tool_use block and a server_tool_use block that has
    // no result block"
    $fake = new ClientFake([runnerReply([Blocks::serverToolUse(), Blocks::toolUse('get_weather', ['location' => 'Paris'])]), runnerAnswer()]);

    $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: $thread)->runUntilDone();
    $messages = runnerSent($fake)[1]['messages'];

    expect(end($messages)['content'])->toHaveCount(1)
        ->and(end($messages)['content'][0]['tool_use_id'])->toBe('toolu_01T1x1fJ34qAmk2tNTrN7Up6');
})->with([true, false]);

test('a refusal, a max_tokens cut and max_iterations end the run', function () {
    $refused = new ClientFake([runnerReply([], 'refusal')]);
    $bounded = new ClientFake([runnerCalls(), runnerCalls()]);
    $ran = 0;
    // the handle tool calls page: a tool_use at max_tokens can be incomplete
    $cut = new ClientFake([runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'])], 'max_tokens')]);
    $counting = Tool::make('get_weather', function (string $location) use (&$ran): string {
        $ran++;

        return '20°C';
    });

    expect($cut->messages()->toolRunner(runnerParameters(), [$counting])->runUntilDone()->stop_reason)->toBe('max_tokens')
        ->and($cut->sent(Messages::class))->toHaveCount(1)
        ->and($ran)->toBe(0);

    expect($refused->messages()->toolRunner(runnerParameters(), [runnerWeather()])->runUntilDone()->stop_reason)->toBe('refusal')
        ->and($refused->sent(Messages::class))->toHaveCount(1)
        ->and(iterator_to_array($bounded->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], maxIterations: 1), false))->toHaveCount(1)
        ->and($bounded->sent(Messages::class))->toHaveCount(1);
});

test('a call made from code execution runs, and its container goes on the next request', function () {
    // composed: the programmatic tool calling page's call from code execution, in its container
    $call = [...Blocks::toolUse('get_weather', ['location' => 'Paris']), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB']];
    $fake = new ClientFake([CreateResponse::fake(['content' => [$call], 'stop_reason' => 'tool_use', 'container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false);

    foreach ($runner as $reply) {
        $runner->addTools(runnerSum());
    }

    $second = runnerSent($fake)[1];

    expect($second['container'])->toBe('container_011CRrLVTn2mHGgrjvFXRUvj')
        // the tool change waits: code execution takes a message of tool results alone
        ->and(array_column($second['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and($second['messages'][2]['content'][0]['content'])->toBe('{"temperature":"20°C","condition":"Sunny"}');
});

test('pushMessages() during a reply hands the history to the caller for that turn', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $runner->pushMessages($reply, ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees', 'cache_control' => ['type' => 'ephemeral']],
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '42'],
            ]]);
        }
    }

    expect(runnerSent($fake)[1]['messages'][2]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(runnerSent($fake)[1]['messages'])->toHaveCount(3);
});

test('addTools() and removeTools() change what runs without touching tools, in a system message', function () {
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'])]), runnerReply([Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27])], id: 'msg_011CgZT9zeQfqX2AGTJXoTEF'), runnerAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')]);
    $runner = $fake->messages()->toolRunner([...runnerParameters(), 'betas' => ['inline-tools-2026-09-15']], [runnerWeather()]);

    foreach ($runner as $reply) {
        if ($reply->id === 'msg_011CgZT9wyRuVTS1vFiVBniU') {
            $runner->addTools(runnerSum());
            $runner->removeTools('get_weather');
        }
    }

    $second = runnerSent($fake)[1];

    expect(array_column($second['messages'], 'role'))->toBe(['user', 'system'])
        ->and($second['messages'][1]['content'][0])->toBe(['type' => 'tool_addition', 'tool' => ['type' => 'tool_definition', 'definition' => runnerSum()->toArray()]])
        ->and($second['messages'][1]['content'][1])->toBe(['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'get_weather']])
        ->and($second['messages'][0]['content'][0]['content'])->toBe("Error: Tool 'get_weather' not found")
        ->and(runnerSent($fake)[2]['messages'][0]['content'][0]['content'])->toBe('42');
});

test('compactBeforeNextTurn() compacts after the turn, on a fork, and the history becomes the summary', function () {
    $fake = new ClientFake([runnerCalls(), runnerCompaction(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner([...runnerParameters(), 'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]]], [runnerWeather(), runnerSum()]);
    $stops = [];

    foreach ($runner as $reply) {
        $stops[] = $reply->stop_reason;

        if ($reply->stop_reason === 'tool_use') {
            $runner->compactBeforeNextTurn();
        }
    }

    [, $compaction, $after] = runnerSent($fake);

    expect($stops)->toBe(['tool_use', 'compaction', 'end_turn'])
        ->and($compaction['compaction'])->toBe(['type' => 'summarize'])
        // the turn's results are in what it summarizes
        ->and(array_column($compaction['messages'], 'role'))->toBe(['user', 'assistant', 'user'])
        ->and(array_column($compaction['messages'][2]['content'], 'type'))->toBe(['tool_result', 'tool_result'])
        ->and($compaction['output_config'])->toBe(['effort' => 'low'])
        // the API takes no `compaction` with a `thread`, nor the block it gives back
        ->and($compaction)->not->toHaveKey('thread')
        ->and($after)->not->toHaveKey('thread')
        ->and($after['messages'][0]['content'][0]['type'])->toBe('compaction');
});

test('the parameters are given in snake case, and what the runner sets itself is refused', function () {
    $fake = new ClientFake([runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], maxIterations: 3, thread: false);

    $runner->setMessagesParams(fn (array $parameters): array => [...$parameters, 'max_tokens' => 2048, 'max_iterations' => 5]);

    expect($runner->getParams())->toMatchArray(['model' => 'claude-haiku-4-5', 'max_tokens' => 2048, 'max_iterations' => 5])
        ->and(fn () => $fake->messages()->toolRunner([...runnerParameters(), 'tools' => []]))->toThrow(InvalidArgumentException::class, 'own argument')
        ->and(fn () => $fake->messages()->toolRunner([...runnerParameters(), 'thread' => ['type' => 'create']]))->toThrow(InvalidArgumentException::class, '`thread`')
        ->and(fn () => $fake->messages()->toolRunner([...runnerParameters(), 'compaction' => ['type' => 'summarize']]))->toThrow(InvalidArgumentException::class, 'compactBeforeNextTurn');

    $runner->runUntilDone();

    expect(fn () => $runner->runUntilDone())->toThrow(RuntimeException::class, 'runs once')
        ->and(runnerSent($fake)[0]['max_tokens'])->toBe(2048);
});

test('every reply keeps its own key across a compaction, which drops an output_config left empty', function () {
    $fake = new ClientFake([runnerCalls(), runnerCompaction(), runnerAnswer()]);
    $format = ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]];
    $runner = $fake->messages()->toolRunner([...runnerParameters(), 'output_config' => $format, 'fallbacks' => [['model' => 'claude-opus-4-8', 'output_config' => $format]]], [runnerWeather(), runnerSum()], thread: false);
    $stops = [];

    foreach ($runner as $key => $reply) {
        $stops[$key] = $reply->stop_reason;

        // asked for again while the compaction response is handled, it does nothing
        if (in_array($reply->stop_reason, ['tool_use', 'compaction'], true)) {
            $runner->compactBeforeNextTurn();
        }
    }

    expect($stops)->toBe([0 => 'tool_use', 1 => 'compaction', 2 => 'end_turn'])
        ->and(runnerSent($fake)[1])->not->toHaveKey('output_config')
        ->and(runnerSent($fake)[1]['fallbacks'])->toBe([['model' => 'claude-opus-4-8']])
        ->and(runnerSent($fake)[2]['output_config'])->toBe($format)
        ->and(runnerSent($fake)[2]['fallbacks'][0]['output_config'])->toBe($format)
        ->and(runnerSent($fake)[2]['messages'][0]['content'][0]['type'])->toBe('compaction');
});

test('a compaction asked for on the last reply runs after it, and the run stops there', function () {
    $fake = new ClientFake([runnerAnswer(), runnerCompaction()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false);
    $stops = [];

    foreach ($runner as $reply) {
        $stops[] = $reply->stop_reason;
        $runner->compactBeforeNextTurn();
    }

    expect($stops)->toBe(['end_turn', 'compaction'])
        ->and(runnerSent($fake)[1]['compaction'])->toBe(['type' => 'summarize'])
        ->and($fake->sent(Messages::class))->toHaveCount(2);
});

test('a refused model\'s unanswered call neither keeps a compaction from running nor goes back with it', function (bool $thread) {
    // composed: a streamed turn as finalMessage() gives it, the refused model's call before the fallback's answer
    $final = runnerReply([
        Blocks::toolUse('get_weather', ['location' => 'Paris']),
        ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']],
        Blocks::text('It is 20°C and sunny in Paris.'),
    ], 'end_turn');
    $fake = new ClientFake([$final, runnerCompaction()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: $thread);

    foreach ($runner as $reply) {
        $runner->compactBeforeNextTurn();
    }

    expect(runnerSent($fake))->toHaveCount(2)
        ->and(runnerSent($fake)[1]['compaction'])->toBe(['type' => 'summarize'])
        ->and(array_column(runnerSent($fake)[1]['messages'][1]['content'], 'type'))->toBe(['fallback', 'text']);
})->with(['threaded' => true, 'unthreaded' => false]);

test('compactBeforeNextTurn() is refused beside a compaction edit, which the API takes with no compaction block', function () {
    $fake = new ClientFake;
    $runner = $fake->messages()->toolRunner([...runnerParameters(), 'context_management' => ['edits' => [['type' => 'compact_20260112']]]], thread: false);

    expect(fn () => $runner->compactBeforeNextTurn())->toThrow(LogicException::class, 'compaction edit');
});

test('a thread of your own brings its tools when none are given, and its compaction is refused', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $thread = $fake->messages()->thread([...runnerParameters(), 'tools' => [runnerWeather(), runnerSum()]]);

    $fake->messages()->toolRunner([], thread: $thread)->runUntilDone();

    expect(array_column(runnerSent($fake)[0]['tools'], 'name'))->toBe(['get_weather', 'calculate_sum'])
        ->and(runnerSent($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and(runnerSent($fake)[1]['messages'][0]['content'][1]['content'])->toBe('42')
        ->and(fn () => $fake->messages()->toolRunner([], thread: $fake->messages()->thread([...runnerParameters(), 'compaction' => ['type' => 'summarize']])))->toThrow(InvalidArgumentException::class, 'compactBeforeNextTurn');
});

test('tools given with a thread of your own replace its tools, and a compaction set on it later is refused before it is sent', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $thread = $fake->messages()->thread([...runnerParameters(), 'tools' => [runnerWeather()]]);
    $runner = $fake->messages()->toolRunner([], [runnerSum()], thread: $thread);

    expect(function () use ($runner, $thread): void {
        foreach ($runner as $reply) {
            $thread->update(['compaction' => ['type' => 'summarize']]);
        }
    })->toThrow(InvalidArgumentException::class, 'compactBeforeNextTurn')
        ->and(array_column(runnerSent($fake)[0]['tools'], 'name'))->toBe(['calculate_sum'])
        ->and($fake->sent(Messages::class))->toHaveCount(1);

    $early = new ClientFake([runnerAnswer()]);
    $thread = $early->messages()->thread(runnerParameters());
    $runner = $early->messages()->toolRunner([], [runnerSum()], thread: $thread);
    $thread->update(['compaction' => ['type' => 'summarize']]);

    expect(fn () => $runner->runUntilDone())->toThrow(InvalidArgumentException::class, 'compactBeforeNextTurn')
        ->and($early->sent(Messages::class))->toBeEmpty();
});

test('setMessagesParams() with tools set to null sends none, and pushMessages() with nothing in it takes nothing over', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false);

    foreach ($runner as $reply) {
        $runner->pushMessages([]);
    }

    $runner = (new ClientFake([runnerAnswer()]))->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false);
    $runner->setMessagesParams(['tools' => null]);

    expect(runnerSent($fake)[1]['messages'][2]['content'][1]['content'])->toBe('42')
        ->and($runner->getParams())->not->toHaveKey('tools');
});

test('a handler without a name is sent as its definition and answers its toolset, a ToolError of its own as the answer', function () {
    $seen = [];
    // composed: a screenshot call to the computer toolset the computer and browser page shows
    $calls = runnerReply([[...Blocks::toolUse('screenshot'), 'toolset_name' => 'computer']]);
    $fake = new ClientFake([$calls, runnerAnswer(), $calls, runnerAnswer('msg_01XFDUDYJgAACzvnptvVoYEL')]);

    $fake->messages()->toolRunner(runnerParameters(), [new ScreenshotToolset])->runUntilDone();
    $fake->messages()->toolRunner(runnerParameters(), [new ScreenshotToolset(refuses: true)])
        ->onToolCall(function (array $call, array $result, ?Throwable $error) use (&$seen): void {
            $seen[] = $error;
        })
        ->runUntilDone();

    expect(runnerSent($fake)[0]['tools'])->toBe([['type' => 'computer_toolset_20260801']])
        ->and(runnerSent($fake)[1]['messages'][0]['content'][0])->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'toolset_name' => 'computer', 'content' => 'A screenshot.'])
        ->and(runnerSent($fake)[3]['messages'][0]['content'][0])->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => 'The screen is locked.', 'is_error' => true, 'toolset_name' => 'computer'])
        ->and($seen)->toBe([null]);
});

test('addTools() and removeTools() refuse a toolset, which a message can\'t define, as the SDKs do', function () {
    $runner = (new ClientFake)->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false);

    expect(fn () => $runner->addTools(new ScreenshotToolset))->toThrow(ToolsetException::class, "addTools() can't add the 'computer' toolset")
        ->and(fn () => $runner->addTools(['type' => 'browser_toolset_20260801']))->toThrow(ToolsetException::class, "addTools() can't add the 'browser' toolset")
        ->and(fn () => $runner->removeTools(new ScreenshotToolset))->toThrow(ToolsetException::class, "removeTools() can't remove the 'computer' toolset");

    $fake = new ClientFake([runnerAnswer()]);
    $withToolset = $fake->messages()->toolRunner([...runnerParameters(), 'betas' => ['inline-tools-2026-09-15']], [runnerWeather(), new ScreenshotToolset], thread: false);

    // refused by its name too, and a call with one toolset among its arguments changes nothing
    expect(fn () => $withToolset->removeTools('get_weather', 'computer'))->toThrow(ToolsetException::class, "removeTools() can't remove the 'computer' toolset")
        ->and(fn () => $withToolset->addTools(runnerSum(), new ScreenshotToolset))->toThrow(ToolsetException::class, "addTools() can't add the 'computer' toolset");

    $withToolset->runUntilDone();

    expect(array_column(runnerSent($fake)[0]['messages'], 'role'))->toBe(['user']);
});

test('removeTools() takes a tool, and a plain definition added takes the place of a runnable tool of its name', function () {
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'])]), runnerReply([Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27])]), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner([...runnerParameters(), 'betas' => ['inline-tools-2026-09-15']], [runnerWeather(), runnerSum()], thread: false);
    $turn = 0;

    foreach ($runner as $reply) {
        if (++$turn === 1) {
            $runner->removeTools(runnerWeather());
            $runner->addTools(runnerSum()->toArray());
        }
    }

    expect(runnerSent($fake)[1]['messages'][2]['content'][0]['content'])->toBe("Error: Tool 'get_weather' not found")
        ->and(array_column(runnerSent($fake)[1]['messages'][3]['content'], 'type'))->toBe(['tool_removal', 'tool_addition'])
        ->and(runnerSent($fake)[2]['messages'][5]['content'][0]['content'])->toBe("Error: Tool 'calculate_sum' not found");
});

test('a tool removed in a system message of the history, in a mid_conv_system block or a compaction block, is a tool never defined', function () {
    // composed: the tool_removal the messages page names, on its own, in a mid_conv_system block and in a compaction's tool_changes
    $removal = ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'get_weather']];
    $histories = [
        [...runnerParameters()['messages'], ['role' => 'system', 'content' => [$removal]]],
        [...runnerParameters()['messages'], ['role' => 'system', 'content' => [['type' => 'mid_conv_system', 'content' => [$removal]]]]],
        [['role' => 'assistant', 'content' => [['type' => 'compaction', 'content' => 'The user asked about the weather in Paris.', 'tool_changes' => [$removal]]]], ...runnerParameters()['messages']],
    ];

    foreach ($histories as $messages) {
        $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
        $fake->messages()->toolRunner([...runnerParameters(), 'messages' => $messages], [runnerWeather(), runnerSum()], thread: false)->runUntilDone();

        expect(array_column(runnerSent($fake)[1]['messages'][3]['content'], 'content'))->toBe(["Error: Tool 'get_weather' not found", '42']);
    }
});

test('on a thread, a caller who pushes the results takes the turn over, and the next request continues with them', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()]);
    $results = ['role' => 'user', 'content' => [
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees'],
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '42'],
    ]];

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            // a list among the arguments is its messages
            $runner->pushMessages([$reply, $results]);
        }
    }

    expect(runnerSent($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and(runnerSent($fake)[1]['messages'])->toBe([$results]);
});

test('without a thread, the container goes on when the caller keeps the history too', function () {
    // composed: the programmatic tool calling page's container
    $call = CreateResponse::fake(['content' => [Blocks::toolUse('get_weather', ['location' => 'Paris'])], 'stop_reason' => 'tool_use', 'container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]);
    $fake = new ClientFake([$call, runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: false);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $runner->pushMessages($reply, ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '15 degrees']]]);
        }
    }

    expect(runnerSent($fake)[1]['container'])->toBe('container_011CRrLVTn2mHGgrjvFXRUvj')
        ->and(runnerSent($fake)[1]['messages'])->toHaveCount(3);
});

test('on a thread, a tool change waits too while code execution waits on its results', function () {
    // composed: the programmatic tool calling page's call from code execution, in its container
    $call = [...Blocks::toolUse('get_weather', ['location' => 'Paris']), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_014hJH82Qum7Td6UV8gDXThB']];
    $fake = new ClientFake([CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'content' => [$call], 'stop_reason' => 'tool_use', 'container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()]);

    foreach ($runner as $reply) {
        $runner->addTools(runnerSum());
    }

    expect(array_column(runnerSent($fake)[1]['messages'], 'role'))->toBe(['user'])
        ->and(runnerSent($fake)[1]['messages'][0]['content'][0]['content'])->toBe('{"temperature":"20°C","condition":"Sunny"}');
});

test('a refused model\'s call from code execution doesn\'t hold a tool change back, since nothing answers it', function () {
    // composed: a streamed turn as finalMessage() gives it, the refused model's programmatic call and the fallback's own
    $reply = runnerReply([
        [...Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'), 'caller' => ['type' => 'code_execution_20260120', 'tool_id' => 'srvtoolu_01A09q90qw90lq917835lq9']],
        ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']],
        Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27]),
    ]);
    $fake = new ClientFake([$reply, runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false);

    foreach ($runner as $item) {
        if ($item->stop_reason === 'tool_use') {
            $runner->removeTools('get_weather');
        }
    }

    expect(array_column(runnerSent($fake)[1]['messages'], 'role'))->toBe(['user', 'assistant', 'user', 'system']);
});

test('while a compaction response is handled, the history is locked, but the same history goes through', function () {
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_time')]), runnerCompaction(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [Tool::make('get_time', fn (): string => '09:00')]);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'tool_use') {
            $runner->compactBeforeNextTurn();
        }

        if ($reply->stop_reason === 'compaction') {
            // the history holds the reply's empty tool inputs as a new object on each read, so they compare by value
            $runner->setMessagesParams(fn (array $parameters): array => $parameters);

            expect(fn () => $runner->pushMessages(['role' => 'user', 'content' => 'Hello']))->toThrow(LogicException::class, 'compacted')
                ->and(fn () => $runner->setMessagesParams(['messages' => []]))->toThrow(LogicException::class, 'compacted');
        }
    }

    expect($fake->sent(Messages::class))->toHaveCount(3);
});

test('an answer made for the reply is never sent after a message the caller pushed', function () {
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false);

    foreach ($runner as $turn => $reply) {
        if ($turn === 0) {
            $runner->pushMessages(['role' => 'user', 'content' => 'Never mind, what time is it?']);
            $runner->generateToolResponse();
        }
    }

    expect(array_column(runnerSent($fake)[1]['messages'], 'content'))->toBe([runnerParameters()['messages'][0]['content'], 'Never mind, what time is it?']);
});

test('a discarded reply ends the run without its calls running or the reply staying in the history', function (string $stopReason, bool $thread) {
    $ran = [];
    $tool = Tool::make('get_weather', function (string $location) use (&$ran): string {
        $ran[] = $location;

        return 'Sunny';
    });
    // composed: the page on output that never matches says an earlier call can stay in the reply
    $failed = runnerReply([Blocks::toolUse('get_weather', ['location' => 'Rome'], 'toolu_01T1x1fJ34qAmk2tNTrN7Up6')], $stopReason, 'msg_011CgZT9zeQfqX2AGTJXoTEF');
    $fake = new ClientFake([runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9')]), $failed]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$tool], thread: $thread);
    $answers = [];

    foreach ($runner as $reply) {
        $answers[] = $runner->generateToolResponse();
    }

    expect($reply->stop_reason)->toBe($stopReason)
        ->and($ran)->toBe(['Paris'])
        ->and($answers[1])->toBeNull()
        // the turn before it stays, its results waiting to be sent again
        ->and(array_column($runner->getParams()['messages'], 'role'))->toBe(['user', 'assistant', 'user']);
})->with(['refusal', 'schema_enforcement_failed'])->with(['threaded' => true, 'unthreaded' => false]);

test('a discarded reply pushed onto the history has none of its calls run, changed or not', function (string $stopReason, bool $thread, Closure $copy, ?array $after = null) {
    $ran = 0;
    $tool = Tool::make('get_weather', function (string $location) use (&$ran): string {
        $ran++;

        return 'Sunny';
    });
    $fake = new ClientFake([runnerReply([Blocks::text('Let me check.'), Blocks::toolUse('get_weather', ['location' => 'Paris']), ...($after === null ? [] : [$after])], $stopReason), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$tool], maxIterations: 2, thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === $stopReason) {
            $runner->pushMessages($copy($reply));
        }
    }

    expect($ran)->toBe(0);
})->with(['refusal', 'schema_enforcement_failed'])->with(['threaded' => true, 'unthreaded' => false])->with([
    'the reply' => [fn (CreateResponse $reply) => $reply],
    'with a cache breakpoint' => [fn (CreateResponse $reply) => ['role' => 'assistant', 'content' => [$reply->toArray()['content'][0], [...$reply->toArray()['content'][1], 'cache_control' => ['type' => 'ephemeral']]]]],
    'without its text' => [fn (CreateResponse $reply) => ['content' => [$reply->toArray()['content'][1]], 'role' => 'assistant']],
    'its block objects' => [fn (CreateResponse $reply) => ['role' => 'assistant', 'content' => $reply->content]],
    'without its fallback block' => [fn (CreateResponse $reply) => ['role' => 'assistant', 'content' => array_values(array_filter($reply->toArray()['content'], fn (array $block): bool => $block['type'] !== 'fallback'))], ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']]],
]);

test('a turn tried again in the run after a failed schema runs its calls, one with the same ID too', function (bool $thread) {
    $ran = 0;
    $tool = Tool::make('get_weather', function (string $location) use (&$ran): string {
        $ran++;

        return 'Sunny';
    });
    // the block builder gives every call the docs' ID unless told another
    $call = Blocks::toolUse('get_weather', ['location' => 'Paris']);
    $fake = new ClientFake([runnerReply([$call], 'schema_enforcement_failed'), runnerReply([$call]), runnerAnswer()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$tool], thread: $thread);
    $answers = [];

    foreach ($runner as $reply) {
        $answers[] = $runner->generateToolResponse();

        if ($reply->stop_reason === 'schema_enforcement_failed') {
            // takes the turn over with the history as it was, so the request goes again
            $runner->setMessagesParams(fn (array $parameters): array => $parameters);
        }
    }

    expect($ran)->toBe(1)
        ->and($reply->stop_reason)->toBe('end_turn')
        ->and($answers[0])->toBeNull()
        ->and($answers[1])->not->toBeNull()
        ->and(runnerSent($fake)[1]['messages'])->toBe(runnerSent($fake)[0]['messages']);
})->with(['threaded' => true, 'unthreaded' => false]);

test('a compaction after a discarded reply leaves the reply out, a call in it no reason to skip it', function (array $content, bool $thread) {
    $failed = runnerReply($content, 'schema_enforcement_failed');
    $fake = new ClientFake([$failed, runnerCompaction()]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], thread: $thread);

    foreach ($runner as $reply) {
        if ($reply->stop_reason === 'schema_enforcement_failed') {
            $runner->compactBeforeNextTurn();
        }
    }

    // an assistant turn without content is a 400
    expect(array_column(runnerSent($fake)[1]['messages'], 'role'))->toBe(['user']);
})->with(['nothing in it' => [[]], 'an earlier call' => [[Blocks::toolUse('get_weather', ['location' => 'Paris'])]]])->with(['threaded' => true, 'unthreaded' => false]);
