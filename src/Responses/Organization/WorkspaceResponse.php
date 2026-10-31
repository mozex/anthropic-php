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
 * A workspace: `archivedAt` null until it's archived, `tags` its string pairs (`[]` when it has none), `dataResidency`
 * where it keeps its data and runs inference, `compartmentId` its encryption compartment, `externalKeyId` the
 * customer-managed key it's encrypted with and `userProfileId` the user profile every request through it must name
 * (each null when it has none). A payload from before a field existed leaves it null, and `toArray()` gains no key.
 *
 * @implements ResponseContract<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>
 */
class WorkspaceResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<string, string>  $tags
     * @param  array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly ?string $displayColor,
        public readonly array $tags,
        public readonly ?WorkspaceDataResidency $dataResidency,
        public readonly ?string $compartmentId,
        public readonly ?string $externalKeyId,
        public readonly ?string $userProfileId,
        public readonly string $createdAt,
        public readonly ?string $archivedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['display_color'] ?? null,
            $attributes['tags'] ?? [],
            isset($attributes['data_residency']) ? WorkspaceDataResidency::from($attributes['data_residency']) : null,
            $attributes['compartment_id'] ?? null,
            $attributes['external_key_id'] ?? null,
            $attributes['user_profile_id'] ?? null,
            $attributes['created_at'],
            $attributes['archived_at'] ?? null,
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
            'name' => $this->name,
            'created_at' => $this->createdAt,
        ];

        // each only when the API sent it: a null or an empty map it sent stays as it came
        if ($this->displayColor !== null) {
            $result['display_color'] = $this->displayColor;
        }

        if ($this->tags !== []) {
            $result['tags'] = $this->tags;
        }

        if ($this->dataResidency !== null) {
            $result['data_residency'] = $this->dataResidency->toArray();
        }

        if ($this->compartmentId !== null) {
            $result['compartment_id'] = $this->compartmentId;
        }

        if ($this->externalKeyId !== null) {
            $result['external_key_id'] = $this->externalKeyId;
        }

        if ($this->userProfileId !== null) {
            $result['user_profile_id'] = $this->userProfileId;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
