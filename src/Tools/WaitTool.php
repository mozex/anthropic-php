<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponseContent;
use Closure;
use LogicException;

/**
 * The wait tool (`wait_20261101`), which Claude calls when it has nothing to do until a running tool ends. With it among
 * the tools, a tool can answer with `ToolRunning`, and the tool runner and a message thread answer Claude's waits. A run
 * ends when Claude only waits, or ends its turn, while a call runs: its result starts the next run. With `$until`, the run
 * holds there instead, until the closure has given it a result.
 */
class WaitTool implements ToolContract
{
    /**
     * @param  int|null  $maxSeconds  the longest one wait can last, 1 to 86400: Claude is told, and `$until` gets it
     * @param  Closure|null  $until  waits for a running call: it gets the runner and the seconds it may take (null for no
     *                               limit), and gives what came to the runner's `finish()`, `progress()` or `pushMessages()`; one that returns
     *                               early with nothing ends the run
     * @param  array<string, mixed>  $options  the definition's other keys, as they are (`cache_control`)
     */
    public function __construct(
        public readonly ?int $maxSeconds = null,
        public readonly ?Closure $until = null,
        public readonly array $options = [],
    ) {
        if (array_intersect_key($options, ['type' => true, 'name' => true, 'max_wait_seconds' => true]) !== []) {
            throw new InvalidArgumentException('The wait tool\'s type and name are fixed (wait_20261101, wait), and its limit is an argument of its own: pass it with maxSeconds:.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['type' => 'wait_20261101', 'name' => 'wait', ...($this->maxSeconds === null ? [] : ['max_wait_seconds' => $this->maxSeconds]), ...$this->options];
    }

    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? ['type' => $toolUse->type, 'name' => $toolUse->name, 'toolset_name' => $toolUse->toolset_name] : $toolUse;

        return ($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'wait' && ($block['toolset_name'] ?? null) === null;
    }

    /**
     * A wait's answer depends on the calls that run, so a message thread writes it with its next turn, and so does the tool
     * runner; a loop of your own over `create()` writes it itself.
     */
    public function result(CreateResponseContent|array $toolUse): never
    {
        throw new LogicException('The wait tool runs nothing: a message thread, or the tool runner, answers its calls with the next turn. In a loop of your own, answer them by what still runs.');
    }
}
