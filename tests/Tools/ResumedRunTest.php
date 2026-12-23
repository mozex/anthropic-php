<?php

declare(strict_types=1);

use Anthropic\Exceptions\OverloadedException;
use Anthropic\Factory;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\StreamingToolRunner;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolRunner;
use GuzzleHttp\Psr7\Response;

/**
 * A tool that notes each call it runs.
 *
 * @param  list<string>  $ran
 */
function notedTool(array &$ran, ?string $fails = null): Tool
{
    return Tool::make('look_up', function (string $city) use (&$ran, $fails): string {
        $ran[] = $city;

        return $city === $fails ? throw new RuntimeException('No such city.') : "{$city}: 20 degrees";
    }, 'Look a city up.');
}

/**
 * @return array<string, mixed>
 */
function lookUp(string $city): array
{
    return ['type' => 'tool_use', 'id' => "toolu_{$city}", 'name' => 'look_up', 'input' => ['city' => $city]];
}

/**
 * @return array<string, mixed>
 */
function lookedUp(string $city): array
{
    return ['type' => 'tool_result', 'tool_use_id' => "toolu_{$city}", 'content' => "{$city}: 20 degrees"];
}

/**
 * A run of the tool over a client that answers with this script.
 *
 * @param  list<string>  $ran
 * @param  array<string, mixed>  $parameters
 */
function resumedRun(ResumableClient $http, array &$ran, bool $streamed = false, bool $eager = false, MessageThread|bool $thread = true, ?array $messages = [RESUMED_ASK], array $parameters = [], int $autoResume = 0, ?string $fails = null): ToolRunner|StreamingToolRunner
{
    return $http->client(fn (Factory $factory): Factory => $autoResume > 0 ? $factory->withAutoResume($autoResume) : $factory)->messages()->toolRunner(
        ['model' => 'claude-opus-5-6', 'max_tokens' => 32768, 'messages' => $messages ?? [], ...($autoResume > 0 ? [] : ['resumption' => ['type' => 'enabled'], 'betas' => ['resumption-2026-10-08']]), ...$parameters],
        [notedTool($ran, $fails)],
        thread: $thread,
        stream: $streamed,
        runToolsEagerly: $eager,
    );
}

/**
 * Two parts of one turn, a call in each: the first cut in its text, the second stopping to have them run.
 *
 * @return list<array<string, mixed>>
 */
function twoParts(string $stop = 'max_tokens'): array
{
    return [
        $stop === 'pause_turn' ? resumable('pause_turn', [lookUp('Paris')], 'token-1') : resumable($stop, [lookUp('Paris'), RESUMED_TEXT], 'token-1', cut: 6),
        resumable('tool_use', [...($stop === 'pause_turn' ? [] : [RESUMED_TEXT]), lookUp('Rome')], replayed: 6),
        resumable('end_turn', [['type' => 'text', 'text' => 'Both are warm.']]),
    ];
}

dataset('runs', ['whole' => [false, false], 'streamed' => [true, false], 'eager' => [true, true]]);

test('a run on a client that resumes by itself answers the calls of every part of a turn, each once', function (bool $streamed, bool $eager, bool $thread) {
    $http = new ResumableClient(...twoParts());
    $ran = [];
    $final = resumedRun($http, $ran, $streamed, $eager, $thread, autoResume: 3)->runUntilDone();
    $results = $http->body(2)['messages'];

    expect($final->stop_reason)->toBe('end_turn')
        ->and($ran)->toBe(['Paris', 'Rome'])
        ->and(end($results))->toBe(['role' => 'user', 'content' => [lookedUp('Paris'), lookedUp('Rome')]])
        ->and($results)->toHaveCount($thread ? 1 : 3);
})->with('runs')->with(['threaded' => [true], 'without a thread' => [false]]);

test('a run over a paused thread resumes its turn first, and answers the calls of every part, each once', function (bool $streamed, bool $eager, bool $stored) {
    $http = new ResumableClient(...twoParts());
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    $first = resumedRun($http, $ran, $streamed, $eager, $thread);

    // without auto-resume, the run ends where the reply was cut
    expect($first->runUntilDone()->stop_reason)->toBe('max_tokens')
        ->and($ran)->toBe($eager ? ['Paris'] : [])
        ->and($thread->isPaused())->toBeTrue();

    $thread = $stored ? pausableThread($http)->restore(json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION)) : $thread;
    $final = resumedRun($http, $ran, $streamed, $eager, $thread, messages: null)->runUntilDone();

    expect($final->stop_reason)->toBe('end_turn')
        ->and($http->body(1)['messages'])->toBe([])
        ->and($http->body(1)['resumption']['token'])->toBe('token-1')
        ->and($ran)->toBe(['Paris', 'Rome'])
        ->and($http->body(2)['messages'])->toBe([['role' => 'user', 'content' => [lookedUp('Paris'), lookedUp('Rome')]]])
        ->and(array_column($thread->messages(), 'role'))->toBe(['user', 'assistant', 'assistant', 'user', 'assistant']);
})->with('runs')->with(['the same thread' => [false], 'its state as JSON' => [true]]);

test('a run goes on with a turn paused by a server tool, its token and its earlier calls with it', function (bool $streamed, bool $eager, bool $thread) {
    $http = new ResumableClient(...twoParts('pause_turn'));
    $ran = [];
    resumedRun($http, $ran, $streamed, $eager, $thread)->runUntilDone();
    $results = $http->body(2)['messages'];

    expect($ran)->toBe(['Paris', 'Rome'])
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(1)['messages'])->toBe($thread ? [] : [RESUMED_ASK, ['role' => 'assistant', 'content' => [lookUp('Paris')]]])
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled'])
        ->and(end($results))->toBe(['role' => 'user', 'content' => [lookedUp('Paris'), lookedUp('Rome')]]);
})->with('runs')->with(['threaded' => [true], 'without a thread' => [false]]);

test('without a thread, a turn paused twice goes back on one message, in its latest container', function () {
    $search = fn (string $id): array => ['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_search', 'input' => ['query' => $id]];
    $container = fn (string $id): array => ['container' => ['id' => $id, 'expires_at' => '2026-12-24T00:00:00Z']];
    $http = new ResumableClient(
        resumable('pause_turn', [$search('srvtoolu_1')], 'token-1', more: $container('container_1')),
        resumable('pause_turn', [$search('srvtoolu_2')], 'token-2', more: $container('container_2')),
        resumable('pause_turn', [$search('srvtoolu_3')]),
        restOfGuide(),
    );
    $ran = [];
    resumedRun($http, $ran, thread: false)->runUntilDone();

    expect($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [$search('srvtoolu_1'), $search('srvtoolu_2')]]])
        ->and($http->body(2)['resumption']['token'])->toBe('token-2')
        ->and($http->body(2)['container'])->toBe('container_2')
        // paused with no token, it goes back with resumption off
        ->and($http->body(3)['resumption'])->toBe(['type' => 'disabled']);
});

test('a reply that holds a token still ends the run when the client resumes by itself', function (bool $thread, string $stop) {
    $part = fn (string $token): array => $stop === 'pause_turn' ? resumable($stop, [RESUMED_TEXT], $token) : pausedGuide($token, $stop);
    $http = new ResumableClient($part('token-1'), $part('token-2'), restOfGuide());
    $ran = [];

    expect(resumedRun($http, $ran, thread: $thread, autoResume: 1)->runUntilDone()->resumptionToken())->toBe('token-2')
        ->and($http->requests)->toHaveCount(2);
})->with(['threaded' => [true], 'without a thread' => [false]])->with(['max_tokens', 'server_timeout', 'pause_turn']);

test('a token given to a run resumes its first turn alone', function (bool $thread) {
    $http = new ResumableClient(resumable('tool_use', [lookUp('Rome')]), restOfGuide());
    $ran = [];
    resumedRun($http, $ran, thread: $thread, messages: [RESUMED_ASK, ['role' => 'assistant', 'content' => [lookUp('Paris')]]], parameters: ['resumption' => ['type' => 'enabled', 'token' => 'token-1']])->runUntilDone();
    $results = $http->body(1)['messages'];

    expect($http->body(0)['resumption']['token'])->toBe('token-1')
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled'])
        ->and(end($results)['content'])->toBe([lookedUp('Paris'), lookedUp('Rome')]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('generateToolResponse() answers every part\'s calls, and the loop sends that answer', function (bool $thread) {
    $http = new ResumableClient(...twoParts('pause_turn'));
    $ran = $answers = [];
    $runner = resumedRun($http, $ran, thread: $thread);

    foreach ($runner as $reply) {
        $answers[] = $runner->generateToolResponse();
    }

    expect($answers)->toBe([null, ['role' => 'user', 'content' => [lookedUp('Paris'), lookedUp('Rome')]], null])
        ->and($ran)->toBe(['Paris', 'Rome']);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('an eager call that ran before a paused turn was ended by a message answers its call, with what it pushed', function () {
    $http = new ResumableClient(twoParts()[0], restOfGuide());
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    $runner = resumedRun($http, $ran, true, true, $thread);
    $runner->onToolCall(fn () => $runner->pushMessages(['role' => 'user', 'content' => 'Looked up just now.']));
    $runner->runUntilDone();
    $thread->send(['role' => 'user', 'content' => 'Never mind Rome.']);

    expect($http->body(1)['messages'])->toBe([
        RESUMED_ASK,
        ['role' => 'assistant', 'content' => [lookUp('Paris'), ['type' => 'text', 'text' => 'An ind']]],
        ['role' => 'user', 'content' => [lookedUp('Paris')]],
        ['role' => 'user', 'content' => 'Looked up just now.'],
        ['role' => 'user', 'content' => 'Never mind Rome.'],
    ])->and($ran)->toBe(['Paris']);
});

test('eager calls run in Claude\'s order across the parts of a turn, a held one never before its time', function (bool $held) {
    $parts = [resumable('pause_turn', [lookUp('Paris')], 'token-1'), resumable('tool_use', [lookUp('Rome'), lookUp('Oslo')]), restOfGuide()];
    $http = new ResumableClient(...$parts);
    $ran = $atEnd = $deferred = [];
    $runner = resumedRun($http, $ran, true, true);

    foreach ($runner as $stream) {
        foreach ($stream as $event) {
            if ($held && $event->type === 'content_block_stop' && ($stream->currentMessage()?->content[0]->id ?? null) === 'toolu_Paris') {
                $runner->deferToolCall('toolu_Paris');
            }
        }

        $atEnd[] = $ran;
        $deferred[] = array_column($runner->deferredToolCalls(), 'id');
    }

    expect($atEnd[1])->toBe($held ? ['Rome', 'Oslo'] : ['Paris', 'Rome', 'Oslo'])
        ->and($deferred[1])->toBe($held ? ['toolu_Paris'] : [])
        ->and($ran)->toBe($held ? ['Rome', 'Oslo', 'Paris'] : ['Paris', 'Rome', 'Oslo'])
        ->and(array_column($http->body(2)['messages'][0]['content'], 'tool_use_id'))->toBe(['toolu_Paris', 'toolu_Rome', 'toolu_Oslo']);
})->with(['none held' => [false], 'the first part\'s held' => [true]]);

test('a run that fails as it resumes, or is left, keeps what ran for the next one', function (bool $fails) {
    $http = new ResumableClient(twoParts()[0], $fails ? overloaded() : restOfGuide(), ...array_slice(twoParts(), 1));
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    resumedRun($http, $ran, true, true, $thread)->runUntilDone();
    $second = resumedRun($http, $ran, true, true, $thread, messages: null);

    if ($fails) {
        expect(fn () => $second->runUntilDone())->toThrow(OverloadedException::class);
    } else {
        foreach ($second as $stream) {
            foreach ($stream as $event) {
                break 2;
            }
        }
    }

    expect($thread->isPaused())->toBeTrue();
    resumedRun($http, $ran, true, true, $thread, messages: null)->runUntilDone();

    expect($ran)->toBe(['Paris', 'Rome'])
        ->and($http->body(2)['resumption']['token'])->toBe('token-1');
})->with(['fails' => [true], 'left' => [false]]);

test('a run refused while it goes on with a paused turn takes that turn back, and one refused later leaves it', function (array $script, int $messages, bool $paused, bool $streamed) {
    $http = new ResumableClient(...$script);
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    $thread->send(RESUMED_ASK);
    resumedRun($http, $ran, $streamed, thread: $thread, messages: null)->runUntilDone();

    expect($thread->messages())->toHaveCount($messages)->and($thread->isPaused())->toBe($paused);
})->with([
    'at once' => [fn () => [twoParts()[0], resumable('refusal', [])], 0, false],
    'after another pause' => [fn () => [twoParts()[0], resumable('pause_turn', [RESUMED_TEXT], 'token-2'), resumable('refusal', [])], 0, false],
    // the turn was done by then, so what was refused is the run's own
    'after its calls ran' => [fn () => [...array_slice(twoParts(), 0, 2), resumable('refusal', [])], 2, true],
])->with(['whole' => [false], 'streamed' => [true]]);

test('a caller who changes a field while handling a resumed reply goes on from the pause', function (bool $thread) {
    $http = new ResumableClient(resumable('pause_turn', [RESUMED_TEXT], 'token-1'), resumable('pause_turn', [RESUMED_TEXT], 'token-2'), restOfGuide());
    $ran = [];
    $runner = resumedRun($http, $ran, thread: $thread);

    foreach ($runner as $index => $reply) {
        if ($index === 1) {
            $runner->setMessagesParams(['max_tokens' => 40000]);
        }
    }

    expect($http->body(2)['max_tokens'])->toBe(40000)
        // the reply being handled is left out, as for any change, so the turn goes on from the one before
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_TEXT]]]);
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('a compaction waits while a turn is paused, and none follows a run that ended on one', function (array $script, array $compacts, bool $thread) {
    $http = new ResumableClient(...$script);
    $ran = [];
    $runner = resumedRun($http, $ran, thread: $thread);

    foreach ($runner as $index => $reply) {
        if ($index === 0) {
            $runner->compactBeforeNextTurn();
        }
    }

    expect(array_map(fn (int $index): bool => isset($http->body($index)['compaction']), array_keys($http->requests)))->toBe($compacts);
})->with([
    'paused' => [fn () => [resumable('pause_turn', [RESUMED_TEXT], 'token-1'), restOfGuide(), resumable('compaction', [['type' => 'compaction', 'content' => 'A guide.']])], [false, false, true]],
    'ended on a token' => [fn () => [pausedGuide()], [false]],
    'ended after thinking alone' => [fn () => [resumable('max_tokens', [RESUMED_THINKING, RESUMED_THINKING], cut: 2)], [false]],
    'ended with nothing whole' => [fn () => [resumable('max_tokens', [RESUMED_THINKING], cut: 2)], [false]],
])->with(['threaded' => [true], 'without a thread' => [false]]);

test('a cut call never runs, and one before a fallback block doesn\'t either', function (bool $streamed, bool $eager) {
    $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']];
    $http = new ResumableClient(
        resumable('max_tokens', [lookUp('Paris'), $fallback, lookUp('Rome'), lookUp('Oslo')], 'token-1', cut: 3),
        resumable('tool_use', [lookUp('Oslo')], replayed: 3),
        restOfGuide(),
    );
    $ran = [];
    resumedRun($http, $ran, $streamed, $eager, autoResume: 2)->runUntilDone();

    expect($ran)->toBe(['Rome', 'Oslo'])
        ->and(array_column($http->body(2)['messages'][0]['content'], 'tool_use_id'))->toBe(['toolu_Rome', 'toolu_Oslo']);
})->with('runs');

test('a call that a dropped resume finished isn\'t taken for the same call finished another way', function () {
    $paris = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look_up', 'input' => ['city' => 'Paris']];
    $dropped = new Response(200, ['Content-Type' => 'text/event-stream'], explode('event: message_delta', resumableEvents(2, resumable('tool_use', [$paris, RESUMED_TEXT], replayed: 10)))[0]);
    $http = new ResumableClient(resumable('max_tokens', [$paris], 'token-1', cut: 10), $dropped, resumable('tool_use', [['input' => ['city' => 'Parma']] + $paris], replayed: 10), restOfGuide());
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    resumedRun($http, $ran, true, true, $thread)->runUntilDone();

    $dropped = resumedRun($http, $ran, true, true, $thread, messages: null);

    expect(fn () => $dropped->runUntilDone())->toThrow(RuntimeException::class);
    $thread = pausableThread($http)->restore(json_encode($thread->toArray()));
    resumedRun($http, $ran, true, true, $thread, messages: null)->runUntilDone();

    expect($ran)->toBe(['Paris', 'Parma'])
        ->and($http->body(3)['messages'][0]['content'][0]['content'])->toBe('Parma: 20 degrees');
});

test('a compaction asked for in a run that ends on a cut text summarizes the text', function () {
    $http = new ResumableClient(resumable('max_tokens', [RESUMED_TEXT], cut: 6), resumable('compaction', [['type' => 'compaction', 'content' => 'A guide.']]));
    $ran = [];
    $runner = resumedRun($http, $ran);

    foreach ($runner as $index => $reply) {
        $index === 0 && $runner->compactBeforeNextTurn();
    }

    expect($http->body(1)['messages'])->toBe([RESUMED_ASK, ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'An ind']]]]);
});

test('a caller who changes a field after a refused resume starts the turn again', function (bool $thread, bool $pushes) {
    $http = new ResumableClient(resumable('pause_turn', [RESUMED_TEXT], 'token-1'), resumable('refusal', []), restOfGuide());
    $ran = [];
    $runner = resumedRun($http, $ran, thread: $thread);

    foreach ($runner as $index => $reply) {
        if ($index === 1) {
            $runner->setMessagesParams(['model' => 'claude-opus-4-8']);
            $pushes && $runner->pushMessages(['role' => 'user', 'content' => 'For a course.']);
        }
    }

    expect($http->body(2)['model'])->toBe('claude-opus-4-8')
        ->and($http->body(2)['resumption'])->toBe(['type' => 'enabled'])
        ->and($http->body(2)['messages'])->toBe([RESUMED_ASK, ...($pushes ? [['role' => 'user', 'content' => 'For a course.']] : [])]);
})->with(['threaded' => [true], 'without a thread' => [false]])->with(['a field alone' => [false], 'and a message' => [true]]);

test('a refused run takes back a paused turn whose resume was dropped before it', function () {
    $dropped = new Response(200, ['Content-Type' => 'text/event-stream'], explode('event: message_delta', resumableEvents(2, restOfGuide()))[0]);
    $http = new ResumableClient(pausedGuide(), $dropped, resumable('refusal', []));
    $ran = [];
    $thread = pausableThread($http);
    $thread->send(RESUMED_ASK);
    iterator_to_array($thread->sendStream(), false);
    expect($thread->messages())->toHaveCount(3);
    resumedRun($http, $ran, thread: $thread, messages: null)->runUntilDone();

    expect($thread->messages())->toBe([])->and($thread->isPaused())->toBeFalse();
});

test('a call a caller went back before is run again when it comes back with another input', function (bool $thread) {
    $paris = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look_up', 'input' => ['city' => 'Paris']];
    $parma = ['input' => ['city' => 'Parma']] + $paris;
    $http = new ResumableClient(resumable('pause_turn', [RESUMED_TEXT], 'token-1'), resumable('tool_use', [$paris]), resumable('tool_use', [$parma]), restOfGuide());
    $ran = [];
    $runner = resumedRun($http, $ran, thread: $thread);

    foreach ($runner as $index => $reply) {
        if ($index === 1) {
            $runner->generateToolResponse();
            $runner->setMessagesParams(['max_tokens' => 40000]);
        }
    }

    $results = $http->body(3)['messages'];
    expect($http->body(2)['resumption']['token'])->toBe('token-1')
        ->and($ran)->toBe(['Paris', 'Parma'])
        ->and(end($results)['content'][0]['content'])->toBe('Parma: 20 degrees');
})->with(['threaded' => [true], 'without a thread' => [false]]);

test('a turn refused again after a caller started it over stays off the thread', function () {
    $http = new ResumableClient(pausedGuide(), resumable('refusal', []), resumable('refusal', []));
    $ran = [];
    $thread = pausableThread($http, ['tools' => [notedTool($ran)]]);
    $thread->send(RESUMED_ASK);
    $runner = resumedRun($http, $ran, thread: $thread, messages: null);

    foreach ($runner as $index => $reply) {
        $index === 0 && $runner->setMessagesParams(['model' => 'claude-opus-4-8']);
    }

    expect($http->body(2)['messages'])->toBe([RESUMED_ASK])
        ->and($thread->isPaused())->toBeFalse()
        ->and($thread->messages())->toBe([]);
});

test('a refused resume by a token of the run\'s own starts over when the caller changes a field', function (bool $thread) {
    $http = new ResumableClient(resumable('refusal', []), restOfGuide());
    $ran = [];
    $runner = resumedRun($http, $ran, thread: $thread, messages: [RESUMED_ASK, ['role' => 'assistant', 'content' => [RESUMED_THINKING]]], parameters: ['resumption' => ['type' => 'enabled', 'token' => 'token-1']]);

    foreach ($runner as $index => $reply) {
        $index === 0 && $runner->setMessagesParams(['model' => 'claude-opus-4-8']);
    }

    expect($http->body(1)['messages'])->toBe([RESUMED_ASK])
        ->and($http->body(1)['resumption'])->toBe(['type' => 'enabled']);
})->with(['threaded' => [true], 'without a thread' => [false]]);
