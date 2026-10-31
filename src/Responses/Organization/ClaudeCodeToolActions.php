<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * How many of one tool's proposals the user accepted and rejected. The acceptance rate is
 * `accepted / (accepted + rejected)`.
 */
class ClaudeCodeToolActions
{
    /**
     * @param  array{accepted: int, rejected: int}  $attributes
     */
    private function __construct(
        public readonly int $accepted,
        public readonly int $rejected,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{accepted: int, rejected: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['accepted'],
            $attributes['rejected'],
            $attributes,
        );
    }

    /**
     * @return array{accepted: int, rejected: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'accepted' => $this->accepted,
            'rejected' => $this->rejected,
        ]);
    }
}
