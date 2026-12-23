<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Responses\Sessions\SessionEvent;

/**
 * A tool call a session tool runner dealt with, and what became of it: `event` is the call (its `id`, `name` and `input`),
 * `outcome` one of the constants, and `result` the event that was sent for it, when there was one.
 */
class SessionToolCall
{
    /**
     * The tool ran, and the session took its result.
     */
    public const ANSWERED = 'answered';

    /**
     * The tool ran and its work goes on (a `ToolRunning`): `sessions()->events()->finish()` gives the result.
     */
    public const RUNNING = 'running';

    /**
     * `confirm` allowed a call of a tool that isn't the runner's: a built-in one, an MCP server's, another client's.
     */
    public const ALLOWED = 'allowed';

    /**
     * `confirm` denied the call.
     */
    public const DENIED = 'denied';

    /**
     * The tool ran, but the API refused its result, and the short error sent in its place too.
     */
    public const REFUSED = 'refused';

    /**
     * The tool ran, but the call was closed before its result came: by an interrupt, by another client, or by an earlier try
     * of this result whose answer got lost.
     */
    public const CLOSED = 'closed';

    /**
     * The call waits for someone else: a decision nobody made yet (`needsConfirmation()`), or a tool the runner doesn't have.
     */
    public const WAITING = 'waiting';

    /**
     * Another run started the call and has no result yet. The runner waits for it, and answers with an error once it counts
     * as lost.
     */
    public const TAKEN = 'taken';

    /**
     * @param  array<string, mixed>|null  $result
     */
    public function __construct(
        public readonly SessionEvent $event,
        public readonly string $outcome,
        public readonly ?array $result = null,
        private readonly bool $needsConfirmation = false,
    ) {}

    /**
     * Whether the call waits for a person to allow it, rather than for its tool.
     */
    public function needsConfirmation(): bool
    {
        return $this->needsConfirmation;
    }

    /**
     * Whether the result that was sent says that the call failed.
     */
    public function isError(): bool
    {
        return ($this->result['is_error'] ?? false) === true;
    }
}
