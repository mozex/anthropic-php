<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Contracts\SessionCallRecordContract;
use Anthropic\Contracts\ToolContract;
use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Tools\Sessions\SessionResult;
use Anthropic\Tools\Sessions\SessionToolRunner;
use Closure;

trait RunsSessionTools
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    abstract public function send(string $sessionId, array $parameters): SentSessionEventsResponse;

    /**
     * The resource these events belong to.
     */
    abstract private function sessions(): SessionsContract;

    /**
     * How a runner pauses, given what the caller asked for: null sleeps.
     *
     * @param  (Closure(int): void)|null  $sleep
     * @return (Closure(int): void)|null
     */
    abstract private function pausing(?Closure $sleep): ?Closure;

    /**
     * Answers the agent's calls of your own tools: each `agent.custom_tool_use` the session waits for runs the `Tool` of that
     * name, and its result goes back. Send the session a message first, then loop over the runner for each call it dealt with, or
     * call `runUntilDone()`. It ends when the session is over, or idle with nothing left for your tools. Nothing is requested
     * until then. A tool gets its call with a `ToolCall` parameter, the session's ID in it; one that returns a `ToolRunning`
     * gives its result later, through `finish()`.
     *
     * A call that needs a person's decision (`ask`) is never run without one. `$confirm` gets each such call, an MCP
     * server's and a built-in tool's too, with the session's ID: true allows it, false denies it, a string denies it with that
     * reason, and null leaves it to someone else; it's asked again at each look until it decides.
     *
     * A call runs once for as long as this process lives. Give a `$record` to have it run once in all: without one, a run
     * after a crash runs again what the last one had started, and so does a second runner beside this one. With one, a call
     * that was started and has no result after `$lostAfter` seconds is answered with an error saying that its outcome is
     * unknown, so keep that above the time your slowest tool takes.
     *
     * @param  list<ToolContract>  $tools
     * @param  (Closure(SessionEvent, string): (bool|string|null))|null  $confirm
     * @param  int  $wait  the seconds it stays while every call left waits for someone else, such as a person's decision
     * @param  int|null  $timeout  the seconds after which it starts no other call and ends; a tool that runs is never cut short
     * @param  (Closure(int): void)|null  $sleep  sleeps the given seconds between two looks; `sleep()` without it
     */
    public function toolRunner(string $sessionId, array $tools = [], ?Closure $confirm = null, ?SessionCallRecordContract $record = null, int $wait = 0, ?int $timeout = null, int $lostAfter = 900, ?Closure $sleep = null): SessionToolRunner
    {
        return new SessionToolRunner($this->sessions(), $sessionId, $tools, $confirm, $record, $wait, $timeout, $lostAfter, $this->pausing($sleep));
    }

    /**
     * Gives the result of a custom tool's call that ran on after its tool returned a `ToolRunning`, from any process: a string,
     * content blocks, or anything else as its JSON; a `ToolError`, or any other exception, says that it failed. A call takes one
     * result, so there's no progress to report, and a second one has no effect.
     */
    public function finish(string $sessionId, string $callId, mixed $output = null): SentSessionEventsResponse
    {
        return $this->send($sessionId, ['events' => [SessionResult::late($callId, $output)]]);
    }
}
