<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Threads\MessageThread;
use Anthropic\Tools\StreamingToolRunner;
use Anthropic\Tools\ToolRunner;

trait RunsTools
{
    /**
     * The agentic loop over these parameters: each reply yielded (each turn's stream, with `stream`), the tools Claude
     * calls run and their results sent, until a reply calls none. It runs over a message thread unless `thread` is
     * false; pass a thread of your own to run over it. It sends nothing until it's iterated.
     *
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages`, but no `tools`
     * @param  list<ToolContract|array<array-key, mixed>>  $tools  tools the runner answers, and plain definitions it only sends
     * @param  bool  $runToolsEagerly  with `stream`, start each tool call while the reply streams
     * @return ($stream is true ? StreamingToolRunner : ToolRunner)
     */
    public function toolRunner(array $parameters, array $tools = [], ?int $maxIterations = null, MessageThread|bool $thread = true, bool $stream = false, bool $runToolsEagerly = false): ToolRunner|StreamingToolRunner
    {
        if ($stream) {
            return new StreamingToolRunner($this, $parameters, $tools, $maxIterations, $thread, $runToolsEagerly);
        }

        if ($runToolsEagerly) {
            throw new InvalidArgumentException('runToolsEagerly needs stream: true, since a reply that isn\'t streamed arrives whole.');
        }

        return new ToolRunner($this, $parameters, $tools, $maxIterations, $thread);
    }
}
