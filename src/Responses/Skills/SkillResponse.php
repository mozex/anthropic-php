<?php

declare(strict_types=1);

namespace Anthropic\Responses\Skills;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Skills\Fakeable;

/**
 * A skill: `latestVersionId` is the version `latest` resolves to, `source->type` where it comes from (`custom`,
 * `anthropic`, `anthropic_example` or `plugin`).
 *
 * @implements ResponseContract<array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>
 */
class SkillResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $displayName,
        public readonly string $latestVersionId,
        public readonly SkillSource $source,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['display_name'],
            $attributes['latest_version_id'],
            SkillSource::from($attributes['source']),
            $attributes['created_at'],
            $attributes['updated_at'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'id' => $this->id,
            'type' => $this->type,
            'display_name' => $this->displayName,
            'latest_version_id' => $this->latestVersionId,
            'source' => $this->source->toArray(),
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ]);
    }
}
