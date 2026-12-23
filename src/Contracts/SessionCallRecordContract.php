<?php

declare(strict_types=1);

namespace Anthropic\Contracts;

/**
 * Where a session tool runner notes each call it takes, so that no other process, and no restart, runs it again: a table,
 * Redis, anything that outlives the process and that every process running the session's tools shares. A state is a small
 * array that survives JSON, the runner's own: keep it as it is, for as long as a call can stay open.
 */
interface SessionCallRecordContract
{
    /**
     * Notes a call that's about to run, and says whether it was free: false when something is noted for it already. It has to
     * be atomic (an insert under a unique key, Redis' `SET NX`), or two runners can both take the call.
     *
     * @param  array<string, mixed>  $state
     */
    public function start(string $callId, array $state): bool;

    /**
     * What's noted for a call, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $callId): ?array;

    /**
     * Replaces what's noted for a call.
     *
     * @param  array<string, mixed>  $state
     */
    public function put(string $callId, array $state): void;
}
