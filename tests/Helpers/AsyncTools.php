<?php

declare(strict_types=1);

use Anthropic\Factory;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\StreamingToolRunner;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunner;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// Pest loads the helpers by name
require_once __DIR__.'/Resumption.php';

/**
 * A client that answers with the next reply of its script, as `ResumableClient` does, once the request's whole history (a
 * thread's kept from the requests before) keeps the rules the async tools pages give; it throws what a request breaks.
 */
class AsyncToolsApi extends ResumableClient
{
    /** @var array<string, array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>}> */
    private array $threads = [];

    /** @var list<list<array<string, mixed>>> each request's whole history */
    public array $histories = [];

    /** @var list<string> the threads lost, by their last reply */
    public array $lost = [];

    /** @var (Closure(array<string, mixed>, list<array<string, mixed>>): mixed)|null what answers a request once the script is through */
    public ?Closure $answers = null;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $thread = $body['thread'] ?? null;
        $before = ['messages' => [], 'tools' => $body['tools'] ?? []];

        if (($thread['type'] ?? null) === 'continue') {
            if (in_array($thread['previous_message_id'], $this->lost, true)) {
                $this->requests[] = $request;

                return threadLost();
            }

            $before = $this->threads[$thread['previous_message_id']] ?? throw new LogicException("No thread {$thread['previous_message_id']}.");
        }

        $history = [...$before['messages'], ...$body['messages']];
        $problems = asyncToolProblems($history, $before['tools'], $body);

        if ($problems !== []) {
            throw new LogicException('Request '.(count($this->requests) + 1)." breaks the API's rules: ".implode(' ', $problems)."\n".json_encode($history, JSON_PRETTY_PRINT));
        }

        $this->histories[] = $history;
        $this->lastContent = null;

        if ($this->script === [] && $this->answers !== null) {
            $this->script[] = ($this->answers)($body, $history);
        }

        $response = parent::sendRequest($request);

        // one whose stream broke off isn't continued
        if ($thread !== null && $this->lastContent !== null) {
            $id = 'msg_'.count($this->requests);
            $this->threads[$id] = ['messages' => [...$history, ['role' => 'assistant', 'content' => $this->lastContent]], 'tools' => $before['tools']];
        }

        return $response;
    }

    /** @var list<array<string, mixed>>|null */
    private ?array $lastContent = null;

    protected function answering(int $number, array $reply): void
    {
        $this->lastContent = resumableMessage($number, $reply)['content'];
    }
}

/**
 * What a history breaks of the rules the API holds async tools to (its "Async tool errors" page).
 *
 * @param  list<array<string, mixed>>  $history
 * @param  list<array<string, mixed>>  $tools
 * @param  array<string, mixed>  $body
 * @return list<string>
 */
function asyncToolProblems(array $history, array $tools, array $body): array
{
    $problems = [];
    $custom = array_column(array_filter($tools, fn (array $tool): bool => ! isset($tool['type'])), 'name');
    $hasWait = in_array('wait_20261101', array_column($tools, 'type'), true);
    $merged = [];

    foreach ($history as $message) {
        $content = is_array($message['content'] ?? null) ? $message['content'] : [['type' => 'text', 'text' => $message['content'] ?? '']];
        $last = count($merged) - 1;

        if ($message['role'] === 'system') {
            continue;
        }

        if ($last >= 0 && $merged[$last]['role'] === $message['role']) {
            array_push($merged[$last]['content'], ...$content);
        } else {
            $merged[] = ['role' => $message['role'], 'content' => $content];
        }
    }

    $resumes = isset($body['resumption']['token']);

    // a turn a server tool paused goes back as it is
    if (! $resumes && end($merged)['role'] !== 'user' && ! MessageThread::waitsForServer(end($merged)['content'])) {
        $problems[] = 'The conversation ends with a reply.';
    }

    $calls = $due = $states = [];
    $async = false;

    foreach ($merged as $index => $message) {
        if ($message['role'] === 'assistant') {
            $due = [];
            $server = [];

            foreach ($message['content'] as $block) {
                if ($block['type'] === 'fallback') {
                    $due = $server = [];
                } elseif ($block['type'] === 'tool_use') {
                    $calls[$block['id']] = $block;
                    $due[$block['id']] = true;
                } elseif ($block['type'] === 'server_tool_use') {
                    $server[$block['id']] = true;
                } elseif (isset($block['tool_use_id'])) {
                    unset($server[$block['tool_use_id']]);
                }
            }

            continue;
        }

        $seen = [];
        $text = false;

        foreach ($message['content'] as $block) {
            if ($block['type'] !== 'tool_result') {
                $text = true;

                continue;
            }

            $id = $block['tool_use_id'];
            $status = $block['status'] ?? null;
            $late = ! isset($due[$id]);

            if ($late && ($merged[$index - 1]['content'] ?? null) === []) {
                $problems[] = "The late result of {$id} follows an empty reply.";
            }

            if ($text) {
                $problems[] = "The result of {$id} comes after other content.";
            }

            if (isset($seen[$id])) {
                $problems[] = "Two results of {$id} have no reply between them.";
            }

            if (! isset($calls[$id]) || ($late && ! isset($states[$id]))) {
                $problems[] = "Unexpected tool_use_id {$id}.";
            } elseif ($late && $states[$id] !== 'running') {
                $problems[] = "A result of {$id} was sent after the call ended.";
            }

            if ($status !== null && array_key_exists('is_error', $block)) {
                $problems[] = "The result of {$id} has both status and is_error.";
            }

            if ($status === 'failed' || ($block['is_error'] ?? false)) {
                $texts = is_string($block['content'] ?? null) ? [$block['content']] : array_map(fn (array $one): string => $one['type'] === 'text' ? $one['text'] : '', $block['content'] ?? []);

                if ($texts === [] || in_array('', $texts, true)) {
                    $problems[] = "The failed result of {$id} isn't text, or is empty.";
                }
            }

            if ($status === 'running' || $late) {
                $async = true;
                $call = $calls[$id] ?? [];

                if (! in_array($call['name'] ?? '', $custom, true) || isset($call['caller'])) {
                    $problems[] = "The call {$id} can't be async.";
                }
            }

            $seen[$id] = true;
            $states[$id] = $status === 'running' ? 'running' : 'ended';
        }

        if (($missing = array_diff_key($due, $seen)) !== []) {
            $problems[] = 'No result right after for '.implode(', ', array_keys($missing)).'.';
        }

        if ($text && ($server ?? []) !== []) {
            $problems[] = 'Text after a reply whose server tool is still running.';
        }

        if ($due === [] && ($server ?? []) !== []) {
            $problems[] = 'A message after a turn a server tool paused.';
        }

        $due = $server = [];
    }

    if ($async && ! $hasWait) {
        $problems[] = 'No wait tool.';
    }

    if ($async && isset($body['compaction'])) {
        $problems[] = 'compaction with a running or late result.';
    }

    // on a thread, a late result goes first in the request's first message
    if (($body['thread']['type'] ?? null) === 'continue') {
        foreach (array_slice($body['messages'], 1) as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
                if ($block['type'] === 'tool_result') {
                    $problems[] = "The result of {$block['tool_use_id']} isn't in the request's first message.";
                }
            }
        }
    }

    return $problems;
}

/**
 * The guide's slow tool: `run_tests` on a package, its call's id after the package.
 *
 * @return array<string, mixed>
 */
function runsTests(string $package = 'api'): array
{
    return ['type' => 'tool_use', 'id' => "toolu_{$package}", 'name' => 'run_tests', 'input' => ['package' => $package]];
}

/**
 * @return array<string, mixed>
 */
function waits(string $id = 'toolu_wait', ?int $seconds = null): array
{
    return ['type' => 'tool_use', 'id' => $id, 'name' => 'wait', 'input' => $seconds === null ? new ArrayObject : ['timeout_seconds' => $seconds]];
}

/**
 * @return array<string, mixed>
 */
function says(string $text): array
{
    return ['type' => 'text', 'text' => $text];
}

/**
 * @return array<string, mixed>
 */
function resultOf(string $id, string $content, ?string $status = null): array
{
    return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $content, ...($status === null ? [] : ['status' => $status])];
}

/**
 * The guide's first running result.
 *
 * @return array<string, mixed>
 */
function stillRuns(string $package = 'api'): array
{
    return resultOf("toolu_{$package}", "Started the tests of {$package}. They are still running.", 'running');
}

const ASYNC_TASK = ['role' => 'user', 'content' => 'Run the tests of the api package and tell me what failed.'];
const ASYNC_OUTCOME = '227 passed, 1 failed: test_login';
const NEWS = 'A result arrived.';
const REPLY_NOW = 'If a message from the user follows that you have not answered and it needs a tool call, make that call now. Otherwise write your reply in a response with no call, even if you can only say that the work is still running. Do not call wait in that response.';

/**
 * The guide's `run_tests` tool, which starts the tests and answers that they run.
 *
 * @param  list<string>  $started
 */
function slowTool(array &$started = []): Tool
{
    return Tool::make('run_tests', function (string $package, ToolCall $call) use (&$started): ToolRunning {
        $started[] = $call->id;

        return new ToolRunning("Started the tests of {$package}. They are still running.");
    }, 'Run the test suite of one package. A run takes minutes.');
}

/**
 * A thread with the guide's slow tool and the wait tool, over an API that holds it to the async tools pages' rules.
 *
 * @param  array<string, mixed>  $parameters
 */
function asyncThread(AsyncToolsApi $api, array $parameters = [], bool $threaded = true, bool $resumes = false): MessageThread
{
    $thread = $api->client(fn (Factory $factory): Factory => $resumes ? $factory->withAutoResume(3) : $factory)->messages()->thread([
        'model' => 'claude-opus-5-6', 'max_tokens' => 1024, 'tools' => [slowTool(), new WaitTool(600)], ...$parameters,
    ]);

    if (! $threaded) {
        $thread->stopThreading();
    }

    return $thread;
}

/**
 * The guide's conversation up to the wait: the tests run, and Claude waits for them.
 */
function waitingThread(AsyncToolsApi $api, bool $threaded = true, bool $resumes = false): MessageThread
{
    $thread = asyncThread($api, threaded: $threaded, resumes: $resumes);
    $thread->send(ASYNC_TASK);
    $thread->send(['role' => 'user', 'content' => [stillRuns()]]);

    return $thread;
}

/**
 * The replies that take a conversation there, then these.
 *
 * @return list<mixed>
 */
function upToTheWait(mixed ...$then): array
{
    return [resumable('tool_use', [runsTests()]), resumable('tool_use', [says('The tests are running.'), waits()]), ...array_values($then)];
}

/**
 * A run of the guide's tools over an API that holds it to the async tools pages' rules.
 *
 * @param  list<mixed>|null  $tools
 * @param  array<string, mixed>|null  $message
 * @param  array<string, mixed>  $parameters
 */
function asyncRun(AsyncToolsApi $api, ?array $tools = null, MessageThread|bool $thread = true, bool $stream = false, bool $eager = false, ?array $message = ASYNC_TASK, array $parameters = [], ?int $maxIterations = null): ToolRunner|StreamingToolRunner
{
    return $api->client(fn (Factory $factory): Factory => $factory)->messages()->toolRunner(
        [...($thread instanceof MessageThread ? [] : ['model' => 'claude-opus-5-6', 'max_tokens' => 1024]), 'messages' => $message === null ? [] : [$message], ...$parameters],
        $tools ?? ($thread instanceof MessageThread ? [slowTool(), new WaitTool(600)] : [slowTool(), packagesTool(), new WaitTool(600)]),
        maxIterations: $maxIterations,
        thread: $thread,
        stream: $stream,
        runToolsEagerly: $eager,
    );
}

/**
 * The guide's quick tool.
 */
function packagesTool(): Tool
{
    return Tool::make('list_packages', fn (): string => 'api, web', 'List the packages in the repository.');
}

/**
 * @return array<string, mixed>
 */
function listsPackages(): array
{
    return ['type' => 'tool_use', 'id' => 'toolu_list', 'name' => 'list_packages', 'input' => new ArrayObject];
}
