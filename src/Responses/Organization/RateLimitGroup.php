<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The group a rate-limit entry applies to: `type` `model_group` (a model family, with its `displayName`), `batch`,
 * `token_count`, `files`, `skills` or `web_search`, and `id`, the group's own ID, the same in every organization.
 * `displayName` is null for every type but `model_group`.
 */
class RateLimitGroup
{
    /**
     * @param  array{type: string, id: string, display_name?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly ?string $displayName,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, id: string, display_name?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['id'],
            $attributes['display_name'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, id: string, display_name?: string}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
            'id' => $this->id,
        ];

        if ($this->displayName !== null) {
            $result['display_name'] = $this->displayName;
        }

        return array_replace($this->attributes, $result);
    }
}
