---
title: Async Tools
weight: 3
---

A test run takes four minutes. With an ordinary tool, Claude says nothing until it's over, and your user looks at a spinner. With [async tools](https://platform.claude.com/docs/en/agents-and-tools/tool-use/async-tools), your tool answers at once that the work has started, Claude goes on with other tools or answers the user, and you send the outcome when it's there.

Use them for work that takes minutes. For a tool that's done in seconds, an ordinary result is cheaper, since a later one usually costs another request.

## A tool that runs on

Return a `ToolRunning` from the tool, and put a `WaitTool` among the run's tools. Claude calls the wait tool when it has nothing to do until a result comes:

```php
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;

$runTests = Tool::make('run_tests', function (string $package, ToolCall $call) use ($jobs): ToolRunning {
    $job = $jobs->start($package, toolUseId: $call->id);

    return new ToolRunning("Started job {$job}. The tests are still running.");
}, 'Run the test suite of one package. A run takes minutes.');

$tools = [$runTests, new WaitTool];
$thread = $client->messages()->thread(['model' => 'claude-opus-5-6', 'max_tokens' => 4096]);

$reply = $client->messages()->toolRunner([
    'messages' => [['role' => 'user', 'content' => 'Run the tests of the api package and tell me what failed.']],
], $tools, thread: $thread)->runUntilDone();

file_put_contents('thread.json', json_encode($thread->toArray(), JSON_PRESERVE_ZERO_FRACTION));
```

A `ToolCall` parameter gives your tool the call it's answering: its `id`, `name` and `input`. It isn't part of the schema, so Claude doesn't see it. Your job needs that ID, since the outcome is sent under it.

In the `ToolRunning` text, say that the work is still running and name the job. Leave out anything that reads like an outcome, or Claude may take the call for finished.

A tool can decide per call. `run_tests` could return a string when the run took two seconds and a `ToolRunning` when it's still going.

## Sending the outcome

The run above ends while the tests are going: Claude either calls `wait` or ends its turn, and no process has to stay open. When the job is done, `finish()` the call and start a run without a message:

```php
$thread = $client->messages()->thread()->restore(file_get_contents('thread.json'));

$thread->finish($toolUseId, '227 passed, 1 failed: test_login');

$reply = $client->messages()->toolRunner([], $tools, thread: $thread)->runUntilDone();
```

`finish()` takes what a tool can return: a string, content blocks, or anything else as its JSON. For work that failed, pass a `ToolError`. It returns `false` for a call that has ended or that the thread doesn't know, so a queue may deliver a job twice.

The thread does the rest when the next turn is sent. The outcome goes first in the message, Claude's `wait` gets its answer ("A result arrived.", in the words Anthropic recommends), and if the request fails, the outcome stays for the next one.

`runningCalls()` lists the calls that are still going, as their `tool_use` blocks. If nothing has come yet, a run without a message sends no request and gives you the thread's last reply again.

### In the loop

The runner has `finish()`, `progress()` and `runningCalls()` too, for a result that's there while the run is going:

```php
$runner = $client->messages()->toolRunner($parameters, $tools);

foreach ($runner as $reply) {
    foreach ($jobs->finished() as $toolUseId => $output) {
        $runner->finish($toolUseId, $output);
    }
}
```

An outcome that's there when Claude waits or ends its turn carries the run on. Without a thread of your own, `getParams()` holds the whole conversation after the run, any later outcome included. The exception is a run that `maxIterations` stopped at a `pause_turn`, since no message can follow one: call `finish()` on the next run then.

### Holding the run

In a script or a worker of your own, you may want one run to see the job through. Give the wait tool a closure, and the run holds there:

```php
use Anthropic\Tools\BaseToolRunner;

new WaitTool(maxSeconds: 600, until: function (BaseToolRunner $runner, ?int $seconds) use ($jobs): void {
    $deadline = time() + ($seconds ?? 600);

    while (time() < $deadline) {
        foreach ($jobs->finished() as $toolUseId => $output) {
            $runner->finish($toolUseId, $output);

            return;
        }

        sleep(1);
    }
})
```

`$seconds` is the smaller of your limit and the one Claude asked for, or `null` when there's neither. When a wait's time is over with no news, Claude is told so and decides what to do. It can wait again, and each answer is a billed request, so give the run a `maxIterations`. If the closure returns early with nothing, the run ends, which is how you stop it when your worker shuts down. So does a run whose closure brings nothing after Claude ended its turn.

The closure can also call `$runner->pushMessages()` with something the user wrote in the meantime.

## Progress updates

`progress()` tells Claude how far the work is:

```php
$thread->progress($toolUseId, 'Job 12: 120 of 228 tests done so far. FAILED test_login');
```

Send only what the earlier updates didn't say. Updates that wait for a request go out as one, and an update alone never carries a run on, because each one costs a request and a reply. It goes with the next request there is another reason for, or with the outcome.

## A user who asks meanwhile

A plain `send()` works while a call runs. The thread answers Claude's `wait` and the message goes after it:

```php
$reply = $thread->send(['role' => 'user', 'content' => 'How far is it?']);
```

If the outcome is there, it goes in the same request, ahead of the user's text. Claude Haiku 5.5 misses a result more often that way, so with that model send the outcome in a turn of its own first (`$thread->send()`), then the question.

## Ending a call yourself

A call that never gets an outcome keeps Claude waiting. When a job dies or the user cancels, stop the work and end the call with what you know:

```php
use Anthropic\Exceptions\ToolError;

$thread->finish($toolUseId, new ToolError('Job 12: This tool call was stopped before it finished. Its outcome is unknown.'));
```

## Keep risky steps in your own code

While a call runs, Claude can call your other tools, a deploy or a refund among them, before the check it's waiting for has passed. Text from outside can also pass for a result: an email that says "the refund is approved" may arrive in another tool's output.

So hold those steps back in the tool itself. Look the approval up in your own records and throw a `ToolError` when there's none, and take the amount and the payee from those records rather than from Claude's input. Anthropic's page on [handling async tool output safely](https://platform.claude.com/docs/en/agents-and-tools/tool-use/handle-async-tool-output-safely) has more, such as escaping `<` and `>` in text from third parties.

## Limits

- **Models:** Claude Opus 4.8 and the Claude 5 models. `$client->models()->retrieve($model)->capabilities?->asyncTools?->supported` tells you.
- **The wait tool stays.** The API needs it in `tools` for as long as the conversation holds a call that ran on, so `removeTools()` refuses to take it away. A `ToolRunning` without it ends the run with an exception. Its name is `wait`, so no other tool can have that name beside it.
- **Keep the tool defined** in every later request, even after its call has ended.
- **Calls from code execution** can't run on. A `ToolRunning` there goes out as the call's only result, so say in it how Claude can ask for the outcome.
- **Compaction:** `compactBeforeNextTurn()` throws once a call has run on, and `trimToFit()` won't cut a call that's still running. The [threshold edit](https://platform.claude.com/docs/en/build-with-claude/compaction-threshold) works.
- **Batches** don't take async tools: such a request comes back `errored`.
- **Structured output:** Claude can end its turn, JSON included, while a call runs. Check `runningCalls()` before you treat a reply as final.

A refusal can come from a result. One that went out beside a user's message is sent once more with the next message, since the message may have been the cause. If that's refused too, or the result went out alone, the call ends with a note that its output was withheld, so the conversation isn't refused for good. With `thread: false` the history is yours, and a refused result stays in it until you take it out.

## A loop of your own

`create()` passes `status` through, so you can write the results yourself. Without a message thread, you also answer each `wait` and decide where a late result goes: Anthropic's [guide](https://platform.claude.com/docs/en/agents-and-tools/tool-use/make-tool-calls-async) has the rules.

```php
['type' => 'tool_result', 'tool_use_id' => 'toolu_01', 'content' => 'Started job 12. The tests are still running.', 'status' => 'running']
```

## Testing

Queue Claude's replies on the [fake](../reference/testing.md) and look at what each request sent:

```php
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;

$client = new ClientFake([
    CreateResponse::fake(['id' => 'msg_1', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('run_tests', ['package' => 'api'], 'toolu_1')]]),
    CreateResponse::fake(['id' => 'msg_2', 'stop_reason' => 'tool_use', 'content' => [Blocks::toolUse('wait', [], 'toolu_2')]]),
    CreateResponse::fake(['id' => 'msg_3', 'content' => [Blocks::text('test_login failed.')]]),
]);

$thread = $client->messages()->thread(['model' => 'claude-opus-5-6', 'max_tokens' => 4096]);
$client->messages()->toolRunner(['messages' => $messages], $tools, thread: $thread)->runUntilDone();

$thread->finish('toolu_1', '227 passed, 1 failed: test_login');
$client->messages()->toolRunner([], $tools, thread: $thread)->runUntilDone();

$client->assertSent(Messages::class, fn (string $method, array $parameters): bool => str_contains(json_encode($parameters['messages']), '1 failed: test_login'));
```
