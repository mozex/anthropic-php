<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The tokens one model used in Claude Code: input, output, cache reads and cache writes.
 */
class ClaudeCodeModelTokens
{
    /**
     * @param  array{cache_creation: int, cache_read: int, input: int, output: int}  $attributes
     */
    private function __construct(
        public readonly int $input,
        public readonly int $output,
        public readonly int $cacheRead,
        public readonly int $cacheCreation,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{cache_creation: int, cache_read: int, input: int, output: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['input'],
            $attributes['output'],
            $attributes['cache_read'],
            $attributes['cache_creation'],
            $attributes,
        );
    }

    /**
     * @return array{cache_creation: int, cache_read: int, input: int, output: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'input' => $this->input,
            'output' => $this->output,
            'cache_read' => $this->cacheRead,
            'cache_creation' => $this->cacheCreation,
        ]);
    }
}
