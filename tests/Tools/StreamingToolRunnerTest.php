<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OverloadedException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\StreamingToolRunner;
use Anthropic\Tools\Tool;

/**
 * Runs the streaming runner over the scripted turns, logging when each tool runs (after how many of its turn's events
 * the loop body had read) and when the body is done with each stream.
 *
 * @param  Closure(StreamingToolRunner, StreamResponse): void|null  $handle
 * @return list<string>
 */
function streamedRun(ClientFake $fake, bool $eager, ?Closure $handle = null, bool $thread = true): array
{
    $log = [];
    $seen = 0;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: $thread, stream: true, runToolsEagerly: $eager);
    $runner->onToolCall(function (array $call) use (&$log, &$seen): void {
        $log[] = "run {$call['name']} after {$seen}";
    });

    foreach ($runner as $stream) {
        $seen = 0;
        $handle?->__invoke($runner, $stream);

        foreach ($stream as $event) {
            $seen++;
        }

        $log[] = 'stream read';
    }

    return $log;
}

test('the streaming runner yields each turn as a stream and sends what the plain runner sends, threaded or not', function (bool $thread) {
    $plain = new ClientFake([runnerCalls(), runnerAnswer()]);
    $streamed = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);

    $plain->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: $thread)->runUntilDone();
    $runner = $streamed->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: $thread, stream: true);
    $items = iterator_to_array($runner, false);

    expect($items)->toHaveCount(2)
        ->each->toBeInstanceOf(StreamResponse::class)
        ->and($runner)->toBeInstanceOf(StreamingToolRunner::class)
        ->and($items[1]->finalText())->toBe('It is 20°C and sunny in Paris, and 15 + 27 is 42.')
        ->and(json_encode(runnerSent($streamed)))->toBe(json_encode(runnerSent($plain)));
})->with(['threaded' => true, 'unthreaded' => false]);

test('runUntilDone() reads every stream and returns the last reply', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);

    $final = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true)->runUntilDone();

    expect($final)->toBeInstanceOf(CreateResponse::class)
        ->and($final->content[0]->text)->toBe('It is 20°C and sunny in Paris, and 15 + 27 is 42.');
});

test('with runToolsEagerly, a call starts while the reply streams, once the caller is done with the event that shows Claude moved on', function () {
    $lazy = streamedRun(new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]), eager: false);
    $eager = streamedRun(new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]), eager: true);

    // the second call's start is the fifth event; the reply's message_delta, with tool_use, the eighth
    expect($lazy)->toBe(['stream read', 'run get_weather after 8', 'run calculate_sum after 8', 'stream read'])
        ->and($eager)->toBe(['run get_weather after 5', 'run calculate_sum after 8', 'stream read', 'stream read']);
});

test('deferToolCall() holds a call until the loop body is done, and deferredToolCalls() lists it', function () {
    $held = [];
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);

    $log = streamedRun($fake, eager: true, handle: function (StreamingToolRunner $runner, StreamResponse $stream) use (&$held): void {
        $stream->onContentBlock(function (CreateResponseContent $block) use ($runner): void {
            if ($block->name === 'get_weather') {
                $runner->deferToolCall($block);
            }
        })->onEnd(function () use ($runner, &$held): void {
            $held[] = array_column($runner->deferredToolCalls(), 'name');
        });
    });

    expect($log)->toBe(['run calculate_sum after 8', 'stream read', 'run get_weather after 8', 'stream read'])
        ->and($held)->toBe([['get_weather'], []]);
});

test('a call runs once, whether a streamed reply started it or generateToolResponse() ran it, and the loop sends that answer', function (bool $stream) {
    $runs = 0;
    $counted = Tool::make('get_weather', function (string $location) use (&$runs): string {
        $runs++;

        return '15 degrees';
    });
    $queue = $stream ? [CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())] : [runnerCalls(), runnerAnswer()];
    $fake = new ClientFake($queue);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$counted, runnerSum()], stream: $stream, runToolsEagerly: $stream);
    $answers = [];

    foreach ($runner as $item) {
        $answers[] = $runner->generateToolResponse();
        $answers[] = $runner->generateToolResponse();
    }

    expect($runs)->toBe(1)
        ->and($answers[0])->toBe($answers[1])
        ->and($answers[0]['content'][0]['content'])->toBe('15 degrees')
        ->and(runnerSent($fake)[1]['messages'])->toBe([$answers[0]])
        ->and($answers[2])->toBeNull();
})->with(['streamed and eager' => true, 'not streamed' => false]);

test('once a refusal hands the reply to a fallback model, no call starts before the reply is done', function () {
    // composed: a call cut short by a refusal, the fallback block the refusal fallback page shows, and the fallback's call
    $spliced = runnerReply([
        Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
        ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']],
        Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27]),
    ]);

    $held = [];
    $log = streamedRun(new ClientFake([CreateStreamedResponse::fake($spliced), CreateStreamedResponse::fake(runnerAnswer())]), eager: true, handle: function (StreamingToolRunner $runner, StreamResponse $stream) use (&$held): void {
        $stream->onContentBlock(fn (CreateResponseContent $block) => $block->type === 'tool_use' ? $runner->deferToolCall($block) : null)
            ->onEnd(function () use ($runner, &$held): void {
                $held[] = array_column($runner->deferredToolCalls(), 'name');
            });
    });

    // a call held after the fallback is still listed, for the caller to confirm; the refused model's never runs
    expect($log)->toBe(['stream read', 'run calculate_sum after 10', 'stream read'])
        ->and($held)->toBe([['calculate_sum'], []]);
});

test('a refused model\'s calls are never answered: only those after the last fallback block run and go back', function (bool $eager, bool $thread) {
    // composed: the refused model finished a call and was cut off in the text after it; the fallback makes its own call
    $spliced = runnerReply([
        Blocks::thinking('The user wants the weather.'),
        Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
        Blocks::text('Now the su'),
        ['type' => 'fallback', 'from' => ['model' => 'claude-fable-5'], 'to' => ['model' => 'claude-opus-4-8']],
        Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27]),
    ]);
    $spliced = CreateResponse::fake([...$spliced->toArray(), 'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'iterations' => [
        ['type' => 'message', 'model' => 'claude-fable-5', 'input_tokens' => 10, 'output_tokens' => 5],
        ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 10, 'output_tokens' => 5],
    ]]]);
    $fake = new ClientFake([CreateStreamedResponse::fake($spliced), CreateStreamedResponse::fake(runnerAnswer())]);

    $log = streamedRun($fake, $eager, thread: $thread);
    $second = runnerSent($fake)[1];

    // started early, before the refusal, or not at all
    expect($log)->toBe($eager
        ? ['run get_weather after 9', 'stream read', 'run calculate_sum after 17', 'stream read']
        : ['stream read', 'run calculate_sum after 17', 'stream read'])
        ->and($second['messages'])->toHaveCount(3)
        ->and(array_column($second['messages'][1]['content'], 'type'))->toBe(['text', 'fallback', 'tool_use'])
        ->and(array_column($second['messages'][2]['content'], 'tool_use_id'))->toBe(['toolu_01T1x1fJ34qAmk2tNTrN7Up6'])
        ->and($second['messages'][2]['content'][0]['content'])->toBe('42');
})->with(['eager' => true, 'not eager' => false])->with(['threaded' => true, 'unthreaded' => false]);

test('a call whose onToolCall() callback throws isn\'t run again when the caller goes on', function (bool $stream, bool $eager) {
    $runs = 0;
    $failed = null;
    $counted = Tool::make('get_weather', function (string $location) use (&$runs): string {
        $runs++;

        return '15 degrees';
    });
    $queue = $stream ? [CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())] : [runnerCalls(), runnerAnswer()];
    $fake = new ClientFake($queue);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$counted, runnerSum()], thread: false, stream: $stream, runToolsEagerly: $eager)
        ->onToolCall(function (array $call) use (&$failed): void {
            if ($failed === null) {
                throw $failed = new RuntimeException('the audit log is down');
            }
        });

    foreach ($runner as $item) {
        try {
            // an eager call runs while the stream is read, the others here
            $runner->generateToolResponse();
        } catch (RuntimeException) {
        }
    }

    expect($failed)->toBeInstanceOf(RuntimeException::class)
        ->and($runs)->toBe(1)
        ->and(array_column(end(runnerSent($fake)[1]['messages'])['content'], 'content'))->toBe(['15 degrees', '42']);
})->with(['not streamed' => [false, false], 'streamed' => [true, false], 'streamed and eager' => [true, true]]);

test('an eager call whose hook throws loses no event: the next call is still listed as held', function () {
    // composed: the page's two calls, the second one's input coming with its start, so its stop is the event the throw is at
    $calls = runnerCalls()->toArray();
    $events = [
        ['type' => 'message_start', 'message' => [...$calls, 'content' => [], 'stop_reason' => null]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => $calls['content'][0]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => $calls['content'][1]],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 89]],
        ['type' => 'message_stop'],
    ];
    $fake = new ClientFake([CreateStreamedResponse::fake($events), CreateStreamedResponse::fake(runnerAnswer())]);
    $held = [];
    $throws = true;
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true, runToolsEagerly: true)
        ->onToolCall(function () use (&$throws): void {
            if ($throws) {
                $throws = false;

                throw new RuntimeException('the audit log is down');
            }
        });

    foreach ($runner as $stream) {
        $runner->deferToolCall('toolu_01T1x1fJ34qAmk2tNTrN7Up6');

        try {
            iterator_to_array($stream);
        } catch (RuntimeException) {
            iterator_to_array($stream);
        }

        $held[] = array_column($runner->deferredToolCalls(), 'name');
    }

    expect($held)->toBe([['calculate_sum'], []])
        ->and(array_column(runnerSent($fake)[1]['messages'][0]['content'], 'tool_use_id'))->toBe(['toolu_01A09q90qw90lq917835lq9', 'toolu_01T1x1fJ34qAmk2tNTrN7Up6']);
});

test('a call that never ends its turn, cut off by max_tokens, never starts early', function () {
    $cut = runnerReply([Blocks::toolUse('get_weather', ['location' => 'Paris'])], 'max_tokens');

    $log = streamedRun(new ClientFake([CreateStreamedResponse::fake($cut)]), eager: true);

    expect($log)->toBe(['stream read']);
});

test('on a thread, a caller who pushes the results during a streamed turn takes it over, and the next turn continues', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true);
    $results = ['role' => 'user', 'content' => [
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees'],
        ['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'content' => '42'],
    ]];

    foreach ($runner as $stream) {
        // with the stream unread: the runner reads the rest before it touches the history
        if ($runner->getParams()['messages'] === runnerParameters()['messages']) {
            $runner->pushMessages(runnerCalls(), $results);
        }
    }

    expect(runnerSent($fake)[1]['thread'])->toBe(['type' => 'continue', 'previous_message_id' => 'msg_011CgZT9wyRuVTS1vFiVBniU'])
        ->and(runnerSent($fake)[1]['messages'])->toBe([$results]);
});

test('a compaction streams too, and its response becomes the history', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerCompaction()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false, stream: true);
    $stops = [];

    foreach ($runner as $stream) {
        $stops[] = $stream->finalMessage()->stop_reason;

        if (count($stops) === 1) {
            $runner->compactBeforeNextTurn();
        }
    }

    expect($stops)->toBe(['tool_use', 'compaction', 'end_turn'])
        ->and(runnerSent($fake)[1]['compaction'])->toBe(['type' => 'summarize'])
        ->and(runnerSent($fake)[2]['messages'][0]['content'][0]['type'])->toBe('compaction');
});

test('runToolsEagerly needs stream: true', function () {
    expect(fn () => (new ClientFake)->messages()->toolRunner(runnerParameters(), runToolsEagerly: true))
        ->toThrow(InvalidArgumentException::class, 'runToolsEagerly needs stream: true');
});

test('an eager turn dropped half read ends when it is dropped, not when the cycle collector runs', function () {
    $ended = false;
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true, runToolsEagerly: true);

    gc_disable();

    try {
        foreach ($runner as $stream) {
            $stream->onEnd(function () use (&$ended): void {
                $ended = true;
            });

            foreach ($stream as $event) {
                break;
            }

            break;
        }

        unset($runner, $stream, $event);

        expect($ended)->toBeTrue();
    } finally {
        gc_enable();
    }
});

test('no call starts early once the caller takes the turn over or stops the run', function () {
    $runs = 0;
    $counting = Tool::make('get_weather', function (string $location) use (&$runs): string {
        $runs++;

        return '15 degrees';
    });
    $sum = Tool::make('calculate_sum', function (float $a, float $b) use (&$runs): string {
        $runs++;

        return '42';
    });

    // taken over while the first call streams, the rest read by the runner
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$counting, $sum], thread: false, stream: true, runToolsEagerly: true);

    foreach ($runner as $turn => $stream) {
        foreach ($stream as $event) {
            if ($turn === 0 && $event->type === 'content_block_start') {
                $runner->pushMessages(['role' => 'user', 'content' => 'Never mind, what time is it?']);

                break;
            }
        }
    }

    expect($runs)->toBe(0);

    // stopped, which ends the stream the caller still holds
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [$counting, $sum], stream: true, runToolsEagerly: true);

    foreach ($runner as $stream) {
        break;
    }

    expect(iterator_to_array($stream))->toBe([])
        ->and($stream->completed())->toBeFalse()
        ->and($runs)->toBe(0);
});

test('a turn whose stream fails stops the run, even when the caller catches the error', function () {
    // the streaming page's error event, after a reply's start
    $failed = CreateStreamedResponse::fake([
        ['type' => 'message_start', 'message' => [...CreateResponse::fake(['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'stop_reason' => null])->toArray(), 'content' => []]],
        ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
    ]);
    $fake = new ClientFake([$failed, CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], stream: true);

    expect(function () use ($runner): void {
        foreach ($runner as $stream) {
            try {
                $stream->finalMessage();
            } catch (OverloadedException) {
                //
            }
        }
    })->toThrow(RuntimeException::class, 'ended before its reply did')
        ->and($fake->sent(Messages::class))->toHaveCount(1);
});

test('a compaction on a thread streams on a fork, and the history becomes the response', function () {
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerCompaction()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true, runToolsEagerly: true);
    $answers = [];
    $held = [];

    foreach ($runner as $stream) {
        $stream->onContentBlock(fn (CreateResponseContent $block) => $block->name === 'get_weather' ? $runner->deferToolCall($block) : null);

        if ($stream->finalMessage()->stop_reason === 'tool_use') {
            $runner->compactBeforeNextTurn();
        }

        $held[] = array_column($runner->deferredToolCalls(), 'name');
        $answers[] = $runner->generateToolResponse();
    }

    [, $compaction, $after] = runnerSent($fake);

    expect($compaction['compaction'])->toBe(['type' => 'summarize'])
        // the API takes no `compaction` with a `thread`, nor the block it gives back
        ->and($compaction)->not->toHaveKey('thread')
        ->and($after)->not->toHaveKey('thread')
        ->and($after['messages'][0]['content'][0]['type'])->toBe('compaction')
        // while the compaction is handled, there's no call to answer or held
        ->and($answers[1])->toBeNull()
        ->and($held)->toBe([['get_weather'], [], []]);
});

test('a streamed reply that never matched its schema runs no call but one started before the stop, and lists none as held', function (string $stopReason, bool $eager) {
    // composed: two calls, the second (strict) left open, as the strict tool use page says a stream can end
    $events = fn (): array => [
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-6', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 25, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_weather', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"location": "Paris"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'name' => 'calculate_sum', 'input' => []]],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null, 'stop_details' => null], 'usage' => ['output_tokens' => 30]],
        ['type' => 'message_stop'],
    ];
    $fake = new ClientFake([CreateStreamedResponse::fake($events())]);
    $held = null;
    $log = streamedRun($fake, eager: $eager, handle: function (StreamingToolRunner $runner, StreamResponse $stream) use (&$held): void {
        $stream->onEnd(function () use ($runner, &$held): void {
            $held = $runner->deferredToolCalls();
        });
    });

    // the first call waits for the event after the one that showed Claude moved on, which is the stop itself
    expect($log)->toBe(['stream read'])
        ->and($held)->toBe([]);
})->with(['schema_enforcement_failed', 'refusal'])->with(['eager' => true, 'lazy' => false]);

test('a held call of a reply that never matched its schema is not listed for the caller to run', function () {
    $reply = CreateResponse::fake(['content' => [Blocks::toolUse('get_weather', ['location' => 'Paris']), Blocks::text('And')], 'stop_reason' => 'schema_enforcement_failed']);
    $fake = new ClientFake([CreateStreamedResponse::fake($reply)]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], stream: true, runToolsEagerly: true);

    foreach ($runner as $stream) {
        $stream->onContentBlock(fn (CreateResponseContent $block) => $block->type === 'tool_use' ? $runner->deferToolCall($block) : null);
        $stream->finalMessage();
    }

    expect($runner->deferredToolCalls())->toBe([]);
});

test('without a thread, a streamed reply\'s container goes on the next request, unless the caller set one or took it away', function (array $given, array $change, ?string $sent) {
    // composed: the programmatic tool calling page's container
    $call = CreateResponse::fake(['content' => [Blocks::toolUse('get_weather', ['location' => 'Paris'])], 'stop_reason' => 'tool_use', 'container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-01-15T14:30:00Z']]);
    $fake = new ClientFake([CreateStreamedResponse::fake($call), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner([...runnerParameters(), ...$given], [Tool::make('get_weather', function (string $location) use (&$runner, $change): string {
        if ($change !== []) {
            $runner->setMessagesParams($change);
        }

        return '20°C';
    })], thread: false, stream: true, runToolsEagerly: true);
    $runner->runUntilDone();

    expect(runnerSent($fake)[1]['container'] ?? null)->toBe($sent);
})->with([
    'the reply\'s' => [[], [], 'container_011CRrLVTn2mHGgrjvFXRUvj'],
    'the caller\'s' => [[], ['container' => 'container_of_mine'], 'container_of_mine'],
    'none, the caller\'s taken away' => [['container' => 'container_of_mine'], ['container' => null], null],
]);

test('the last call of a reply whose stream fails never starts', function () {
    $ran = [];
    $call = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_011CgZT9wyRuVTS1vFiVBniU', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_weather', 'input' => new ArrayObject]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"location": "Paris"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 5]],
        // the error event of the errors page, before message_stop
        ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
    ];
    $fake = new ClientFake([CreateStreamedResponse::fake($call)]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather()], stream: true, runToolsEagerly: true)
        ->onToolCall(function (array $call) use (&$ran): void {
            $ran[] = $call['name'];
        });

    expect(fn () => $runner->runUntilDone())->toThrow(OverloadedException::class)
        ->and($ran)->toBe([]);
});
