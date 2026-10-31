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
 * A workspace's rate-limit entry: `group` the group its `limits` apply to, `rateLimitId` the organization entry it
 * overrides (the ID `update()` takes), and `models` the models in a `model_group` this workspace can use (null for any
 * other group). `limits` holds the workspace's overrides, and with `include_inherited` the organization's values it
 * inherits too, each marked by its `source`. `2023-06-01` also sends a top-level `group_type`, which `2026-10-21`
 * drops; it stays in `toArray()`, and `group->type` holds the same.
 *
 * @implements ResponseContract<array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>
 */
class WorkspaceRateLimitResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, WorkspaceRateLimitValue>  $limits
     * @param  array<int, string>|null  $models
     * @param  array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $workspaceId,
        public readonly string $rateLimitId,
        public readonly RateLimitGroup $group,
        public readonly array $limits,
        public readonly ?array $models,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['workspace_id'],
            $attributes['rate_limit_id'],
            RateLimitGroup::from($attributes['group']),
            array_map(WorkspaceRateLimitValue::from(...), $attributes['limits']),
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
            'type' => $this->type,
            'workspace_id' => $this->workspaceId,
            'rate_limit_id' => $this->rateLimitId,
            'group' => $this->group->toArray(),
            'limits' => array_map(static fn (WorkspaceRateLimitValue $limit): array => $limit->toArray(), $this->limits),
        ];

        // only when the API sent it: the null it sends for a group of another type stays as it came
        if ($this->models !== null) {
            $result['models'] = $this->models;
        }

        return array_replace($this->attributes, $result);
    }
}
