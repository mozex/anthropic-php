<?php

declare(strict_types=1);

namespace Anthropic\Responses\Skills;

class SkillSource
{
    /**
     * @param  array{type: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self($attributes['type'], $attributes);
    }

    /**
     * @return array{type: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, ['type' => $this->type]);
    }
}
