<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Organization\Fakeable;

/**
 * A rate-limit entry: `group` the group its `limits` apply to, and `models` the models in a `model_group` (null for
 * any other group). `2023-06-01` also sends a top-level `group_type`, which `2026-10-21` drops; it stays in
 * `toArray()`, and `group->type` holds the same.
 *
 * @implements ResponseContract<array{id: string, type: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float}>, models?: array<int, string>|null, group_type?: string}>
 */
class RateLimitResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float}>, models?: array<int, string>|null, group_type?: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, RateLimitValue>  $limits
     * @param  array<int, string>|null  $models
     * @param  array{id: string, type: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float}>, models?: array<int, string>|null, group_type?: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly RateLimitGroup $group,
        public readonly array $limits,
        public readonly ?array $models,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float}>, models?: array<int, string>|null, group_type?: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            RateLimitGroup::from($attributes['group']),
            array_map(RateLimitValue::from(...), $attributes['limits']),
            $attributes['models'] ?? null,
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'id' => $this->id,
            'type' => $this->type,
            'group' => $this->group->toArray(),
            'limits' => array_map(static fn (RateLimitValue $limit): array => $limit->toArray(), $this->limits),
        ];

        // only when the API sent it: the null it sends for a group of another type stays as it came
        if ($this->models !== null) {
            $result['models'] = $this->models;
        }

        return array_replace($this->attributes, $result);
    }
}
