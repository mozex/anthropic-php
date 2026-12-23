<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Responses\Sessions\SessionEvent;

/**
 * One tool call as a session's history tells it.
 *
 * @internal
 */
class SessionCall
{
    /**
     * The call itself, null as long as only events that refer to it were read.
     */
    public ?SessionEvent $event = null;

    /**
     * Whether the call was made, or listed by an idle, since the session last ended a turn; null until that shows.
     */
    public ?bool $sessionWaits = null;

    /**
     * How many events were read when an idle last listed the call.
     */
    public int $listedAt = 0;

    /**
     * Why the call's thread stopped, when its latest stop doesn't list the call.
     */
    public ?string $threadStop = null;

    /**
     * The result of the first confirmation, which is the one that counts; anything but `allow` is `deny`.
     */
    public ?string $confirmation = null;

    /**
     * The thread that made the call; null for the primary one, whose events name none.
     */
    public function thread(): ?string
    {
        return $this->event?->sessionThreadId;
    }

    public function isWaitedOn(): bool
    {
        return $this->sessionWaits === true && $this->threadStop === null;
    }

    public function isDenied(): bool
    {
        return $this->event?->evaluatedPermission === 'deny' || $this->confirmation === 'deny';
    }

    public function needsConfirmation(): bool
    {
        // a permission this class doesn't know is asked for too
        return $this->confirmation === null && ! in_array($this->event?->evaluatedPermission, [null, 'allow', 'deny'], true);
    }

    /**
     * Whether a client runs the tool; the server runs its built-in ones, and calls the MCP servers.
     */
    public function isCustom(): bool
    {
        return $this->event?->type === 'agent.custom_tool_use';
    }
}
