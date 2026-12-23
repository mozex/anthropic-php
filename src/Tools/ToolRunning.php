<?php

declare(strict_types=1);

namespace Anthropic\Tools;

/**
 * What a tool returns when its work goes on after the call: Claude gets this as the call's `running` result and carries
 * on, and the outcome follows through `finish()`. Say that the work is still running and what identifies it ("Started job
 * 12. The tests are still running."), nothing that reads like an outcome. The request needs the wait tool (`WaitTool`).
 */
class ToolRunning
{
    /**
     * @param  string|list<array<string, mixed>>  $content  a string or a list of content blocks
     */
    public function __construct(public readonly string|array $content) {}
}
