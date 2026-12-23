<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

use Anthropic\Responses\Messages\CreateResponse;

/**
 * A turn that stopped early with a token to resume it, as the `shouldResume` check of `Factory::withAutoResume()` gets
 * it before each resuming request.
 */
class PausedTurn
{
    /**
     * @internal
     *
     * @param  CreateResponse  $message  the turn so far: the blocks of every request, the last one's stop, the usage of them all, and the last one's headers in `meta()`
     * @param  array<string, mixed>  $parameters  the resuming request as `create()` takes it, its betas included: save it to resume the turn yourself, while its token lasts (24 hours). It holds what your request held, the tokens of its MCP servers included
     * @param  array<string, int>  $resumes  how many times the turn was resumed after each stop reason so far
     * @param  bool  $streamed  whether the turn is being streamed, its usage reported only once the stream ends
     */
    public function __construct(
        public readonly CreateResponse $message,
        public readonly array $parameters,
        public readonly array $resumes,
        public readonly bool $streamed,
    ) {}

    /**
     * How many times the turn was resumed so far.
     */
    public function timesResumed(): int
    {
        return array_sum($this->resumes);
    }
}
