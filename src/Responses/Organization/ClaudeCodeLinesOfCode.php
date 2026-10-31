<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The lines of code Claude Code added and removed, across every file.
 */
class ClaudeCodeLinesOfCode
{
    /**
     * @param  array{added: int, removed: int}  $attributes
     */
    private function __construct(
        public readonly int $added,
        public readonly int $removed,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{added: int, removed: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['added'],
            $attributes['removed'],
            $attributes,
        );
    }

    /**
     * @return array{added: int, removed: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'added' => $this->added,
            'removed' => $this->removed,
        ]);
    }
}
