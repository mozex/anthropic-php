<?php

declare(strict_types=1);

use Anthropic\Exceptions\OverloadedException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;
use GuzzleHttp\Psr7\Response;

/**
 * One of these.
 *
 * @template T
 *
 * @param  list<T>  $of
 * @return T
 */
function oneOf(array $of): mixed
{
    return $of[mt_rand(0, count($of) - 1)];
}

/**
 * An API that answers with a reply of any kind: calls that run on, waits, turns that end, empty and refused replies, ones cut
 * with a token or none, server tools, a fallback model, streams that break off, and errors.
 */
function randomApi(bool $resumes, bool $cuts = true): AsyncToolsApi
{
    $api = new AsyncToolsApi;
    $calls = 0;
    $api->answers = function (array $body, array $history) use ($resumes, $cuts, &$calls): mixed {
        $call = function () use (&$calls): array {
            return runsTests('p'.++$calls);
        };
        $wait = fn (): array => waits('toolu_w'.mt_rand());
        $search = fn (): array => ['type' => 'server_tool_use', 'id' => 'srvtoolu_'.mt_rand(), 'name' => 'web_search', 'input' => ['query' => 'x']];
        $token = fn (): ?string => $resumes && mt_rand(0, 1) ? 'token-'.mt_rand() : null;
        $fallback = ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-6'], 'to' => ['model' => 'claude-opus-4-8']];
        $kind = mt_rand(0, $cuts ? 20 : 15);

        $reply = match ($kind) {
            0, 1, 2 => resumable('tool_use', [$call()]),
            3 => resumable('tool_use', [$call(), $call(), $wait()]),
            4 => resumable('tool_use', [says('Waiting.'), $call()]),
            5, 6, 7 => resumable('tool_use', [$wait()]),
            8, 9 => resumable('end_turn', [says('Done for now.')]),
            10 => resumable('end_turn', []),
            11 => resumable('refusal', oneOf([[], [says('I'), $call()]])),
            12 => resumable('schema_enforcement_failed', [says('{')]),
            13 => overloaded(),
            14 => resumable('tool_use', [$search(), oneOf([$call(), $wait()])]),
            15 => resumable('tool_use', [says('One'), $call(), $wait(), $fallback, oneOf([$call(), $wait()])]),
            16 => resumable('max_tokens', oneOf([[says('One'), says('Cut here.')], [says('Cut here.')], [$wait(), $call(), says('Cut here.')], [$wait(), says('Cut here.')], [$call()]]), $token(), cut: $resumes ? oneOf([0, 3]) : null),
            17 => resumable('max_tokens', [says('The end of it')]),
            18 => resumable('pause_turn', [says('Searching.'), $search()], $token()),
            default => resumable('tool_use', [says('Going to break off.'), $call(), $call()]),
        };

        if (! is_array($reply)) {
            return $reply;
        }

        // a server tool's result is in the next reply
        $last = array_values(array_filter($history, fn (array $one): bool => $one['role'] === 'assistant'));
        $searched = $answered = [];

        foreach ($last === [] ? [] : end($last)['content'] as $block) {
            $searched = $block['type'] === 'server_tool_use' ? [...$searched, $block['id']] : $searched;
            $answered[] = $block['tool_use_id'] ?? null;
        }

        $reply['blocks'] = [...array_map(fn (string $id): array => ['type' => 'web_search_tool_result', 'tool_use_id' => $id, 'content' => []], array_values(array_diff($searched, $answered))), ...$reply['blocks']];

        if ($kind < 19 || ($body['stream'] ?? false) !== true) {
            return $reply;
        }

        $events = explode("\n\n", resumableEvents(mt_rand(), $reply));

        return new Response(200, ['Content-Type' => 'text/event-stream'], implode("\n\n", array_slice($events, 0, mt_rand(1, count($events) - 2)))."\n\n");
    };

    return $api;
}

/**
 * A thread's state but for how its next turn goes out, whatever the order of what waits.
 *
 * @param  array<string, mixed>  $state
 */
function keptState(array $state): string
{
    $late = $state['late'] ?? [];
    ksort($late);

    return json_encode([...array_diff_key($state, ['next' => 1, 'anchor' => 1]), 'late' => $late]);
}

/**
 * Checks that a history has each outcome once: its call can be gone with a refused turn, or its output withheld.
 *
 * @param  list<array<string, mixed>>  $messages
 * @param  list<string>  $outcomes
 */
function eachOutcomeIsThereOnce(array $messages, array $outcomes, string $where): void
{
    $history = json_encode($messages);
    expect($history)->toBeString();

    foreach ($outcomes as $id) {
        // what answers it is there: a call that a cut reply lost has nothing
        if (str_contains($history, "\"tool_use_id\":\"{$id}\"") && preg_match("/\"tool_use_id\":\"{$id}\",\"content\":\"[^\"]*Its output was withheld/", $history) === 0) {
            expect(substr_count($history, "outcome of {$id}."))->toBe(1, "{$where}, {$id}: ".json_encode($messages, JSON_PRETTY_PRINT));
        }
    }
}

/**
 * Random conversations over an API that holds every request to the rules of the async tools pages: runs of every kind and
 * messages, requests that fail, threads that are lost, jobs that end at any moment, turns the caller takes over, forks, and
 * the state stored in between.
 */
test('no conversation breaks the API\'s rules, or loses what came of a call', function (int $seed) {
    mt_srand($seed);
    $resumes = mt_rand(0, 2) === 0;
    $api = randomApi($resumes);
    $fields = $resumes ? ['resumption' => ['type' => 'enabled']] : [];
    $thread = asyncThread($api, $fields, threaded: mt_rand(0, 3) > 0);
    $outcomes = [];
    $ends = function (string $id) use (&$thread, &$outcomes): void {
        expect($thread->finish($id, "outcome of {$id}."))->toBeTrue()
            ->and($thread->finish($id, 'again'))->toBeFalse()
            ->and($thread->progress($id, 'again'))->toBeFalse();
        $outcomes[] = $id;
    };
    // asyncThread()'s own tool, whose job can end at once
    $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use ($ends): ToolRunning {
        mt_rand(0, 4) === 0 && $ends($call->id);

        return new ToolRunning("Started the tests of {$package}. They are still running.");
    }, 'Run the test suite of one package. A run takes minutes.');

    for ($step = 0; $step < 30; $step++) {
        $running = array_column($thread->runningCalls(), 'id');
        $message = ['role' => 'user', 'content' => "Message {$step}"];
        $last = array_values(array_filter($thread->messages(), fn (array $one): bool => $one['role'] === 'assistant'));
        // only results may follow it
        $serves = $last !== [] && MessageThread::waitsForServer($last[count($last) - 1]['content']);

        switch (mt_rand(0, 11)) {
            case 0:
            case 1:
                $running !== [] && $ends(oneOf($running));
                break;
            case 2:
                $running !== [] && expect($thread->progress(oneOf($running), "update {$step}."))->toBeTrue();
                $outcomes !== [] && expect($thread->finish(oneOf($outcomes), 'again'))->toBeFalse();
                break;
            case 3:
                $thread = asyncThread($api, $fields)->restore(oneOf([true, false]) ? json_encode($thread->toArray()) : json_decode(json_encode($thread->toArray()), true));
                break;
            case 4:
                $api->lost[] = (string) $thread->previousMessageId();
                break;
            case 5:
                $thread = $thread->fork();
                break;
            case 6:
                // back to before a message of the user's
                $places = array_keys(array_filter($thread->messages(), fn (array $one): bool => is_string($one['content'])));
                $place = $places === [] ? 0 : oneOf($places);
                $back = $thread->fork($place);
                $thread = $back->leavesCalls() || $back->isPaused() || $serves ? $thread : $back;
                break;
            case 7:
            case 8:
                // a message, when no call waits for its result
                if ($serves || $thread->leavesCalls() || $thread->messages() === []) {
                    break;
                }

                $before = $thread->toArray();

                try {
                    oneOf([true, false]) ? $thread->send($message) : $thread->sendStream($message)->finalMessage();
                } catch (OverloadedException) {
                    // it was never sent: the next turn may start a new thread, and nothing else has changed
                    expect(keptState($thread->toArray()))->toBe(keptState($before), "seed {$seed}, step {$step}");
                } catch (RuntimeException) {
                    // its stream broke off
                }
                break;
            default:
                if ($thread->leavesCalls() && ! $thread->isPaused()) {
                    break;
                }

                $goesOn = $thread->isPaused() || $thread->hasResults() || $running !== [];
                $stream = oneOf([true, false]);

                try {
                    $runner = asyncRun($api, [$tool, new WaitTool(600)], $thread, stream: $stream, eager: $stream && oneOf([true, false]), message: $serves || ($goesOn && oneOf([true, false])) ? null : $message, maxIterations: mt_rand(1, 6));

                    foreach ($runner as $item) {
                        if (! $item instanceof CreateResponse) {
                            continue;
                        }

                        $results = mt_rand(0, 3) === 0 ? $runner->generateToolResponse() : null;
                        $runs = array_column($thread->runningCalls(), 'id');
                        $runs !== [] && mt_rand(0, 2) === 0 && $ends(oneOf($runs));
                        // the caller takes the turn over
                        $results !== null && $runner->pushMessages($item, $results);
                    }
                } catch (OverloadedException|RuntimeException) {
                    // what the run finished stays
                }
        }
    }

    eachOutcomeIsThereOnce($thread->parameters()['messages'], $outcomes, "seed {$seed}");
})->with(range(1, 60));

test('nor does one without a thread, its messages kept by the caller', function (int $seed) {
    mt_srand($seed);
    $api = randomApi(false, cuts: false);
    $messages = [];
    $outcomes = [];

    for ($step = 0; $step < 12; $step++) {
        $runner = null;
        $tool = Tool::make('run_tests', function (string $package, ToolCall $call) use (&$runner, &$outcomes): ToolRunning {
            if (mt_rand(0, 4) === 0 && $runner->finish($call->id, "outcome of {$call->id}.")) {
                $outcomes[] = $call->id;
            }

            return new ToolRunning("Started the tests of {$package}. They are still running.");
        }, 'Run the test suite of one package. A run takes minutes.');
        $stream = oneOf([true, false]);
        $last = array_values(array_filter($messages, fn (array $one): bool => $one['role'] === 'assistant'));
        $serves = $last !== [] && MessageThread::waitsForServer($last[count($last) - 1]['content']);
        $runner = asyncRun($api, [$tool, new WaitTool(600)], false, stream: $stream, eager: $stream && oneOf([true, false]), message: null, parameters: ['messages' => [...$messages, ...($serves ? [] : [['role' => 'user', 'content' => "Message {$step}"]])]], maxIterations: mt_rand(1, 6));

        try {
            foreach ($runner as $item) {
                $runs = array_column($runner->runningCalls(), 'id');

                if ($runs !== [] && mt_rand(0, 2) === 0) {
                    $outcomes[] = $id = oneOf($runs);
                    expect($runner->finish($id, "outcome of {$id}."))->toBeTrue();
                }
            }
        } catch (OverloadedException) {
            // what the run finished stays
        }

        foreach ($runner->runningCalls() as $call) {
            if (mt_rand(0, 2) === 0) {
                expect($runner->finish($call['id'], "outcome of {$call['id']}."))->toBeTrue()
                    ->and($runner->finish($call['id'], 'again'))->toBeFalse();
                $outcomes[] = $call['id'];
            }
        }

        $messages = $runner->getParams()['messages'];
    }

    eachOutcomeIsThereOnce($messages, $outcomes, "seed {$seed}");
})->with(range(1, 40));
