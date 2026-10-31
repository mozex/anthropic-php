<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Whether a workspace encrypts its data with an external key: `type` `attached` while any workspace, live or
 * archived, uses it, or `unattached` for a key nothing uses yet, which does nothing and can be deleted.
 */
class ExternalKeyAttachment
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
