<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Contracts\ToolContract;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\ToolRunner;

trait RunsTools
{
    /**
     * The agentic loop over these parameters: each reply yielded, the tools Claude calls run and their results sent,
     * until a reply calls none. It runs over a message thread unless `thread` is false; pass a thread of your own to run
     * over it. It sends nothing until it's iterated.
     *
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages`, but no `tools`
     * @param  list<ToolContract|array<array-key, mixed>>  $tools  tools the runner answers, and plain definitions it only sends
     */
    public function toolRunner(array $parameters, array $tools = [], ?int $maxIterations = null, MessageThread|bool $thread = true): ToolRunner
    {
        return new ToolRunner($this, $parameters, $tools, $maxIterations, $thread);
    }
}
