<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Threads\MessageThread;

trait StartsThreads
{
    /**
     * A conversation the API keeps between requests (the `message-threads-2026-08-12` beta), so each turn sends only
     * its new messages. It sends nothing until its first `send()`.
     *
     * @param  array<string, mixed>  $parameters  the fields of `create()`, with `messages` as the start of the history
     * @param  bool  $continueUnthreaded  on a request the API can't thread, go on without a thread instead of throwing
     */
    public function thread(array $parameters = [], bool $continueUnthreaded = false): MessageThread
    {
        return new MessageThread($this, $parameters, $continueUnthreaded);
    }
}
