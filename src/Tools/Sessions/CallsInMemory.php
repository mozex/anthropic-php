<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Contracts\SessionCallRecordContract;

/**
 * The record of a runner that was given none: it knows the calls of its own process only.
 *
 * @internal
 */
class CallsInMemory implements SessionCallRecordContract
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $states = [];

    public function start(string $callId, array $state): bool
    {
        if (isset($this->states[$callId])) {
            return false;
        }

        $this->states[$callId] = $state;

        return true;
    }

    public function find(string $callId): ?array
    {
        return $this->states[$callId] ?? null;
    }

    public function put(string $callId, array $state): void
    {
        $this->states[$callId] = $state;
    }
}
