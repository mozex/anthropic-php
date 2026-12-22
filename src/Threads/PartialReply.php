<?php

declare(strict_types=1);

namespace Anthropic\Threads;

use Anthropic\Responses\Messages\CreateResponse;

/**
 * The part of a streamed reply that arrived before its stream ended early (its finished blocks, and its unfinished
 * text), or a reply that ran out of tokens on a tool call. A thread records it, and the next turn sends it again in a new
 * thread, without the calls that got no result.
 *
 * @internal
 */
class PartialReply
{
    public function __construct(public readonly CreateResponse $message) {}
}
