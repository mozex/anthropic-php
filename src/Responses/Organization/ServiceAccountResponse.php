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
 * A service account (`svac_...`), the non-human identity that service account keys and workload identity federation
 * tokens act as: `name` its slug, which never changes, `organizationRole` `admin` or `developer`, `archivedAt` null
 * until it's archived. Each `...ActorId` is the `user_` or `svac_` ID of who created, last updated or archived it,
 * null when there's none. A nullable field is re-serialized only when not null, so a null the API sent stays as it
 * came and none is added.
 *
 * @implements ResponseContract<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}>
 */
class ServiceAccountResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $organizationRole,
        public readonly string $createdAt,
        public readonly ?string $createdByActorId,
        public readonly string $updatedAt,
        public readonly ?string $updatedByActorId,
        public readonly ?string $archivedAt,
        public readonly ?string $archivedByActorId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['description'] ?? null,
            $attributes['organization_role'],
            $attributes['created_at'],
            $attributes['created_by_actor_id'] ?? null,
            $attributes['updated_at'],
            $attributes['updated_by_actor_id'] ?? null,
            $attributes['archived_at'] ?? null,
            $attributes['archived_by_actor_id'] ?? null,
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
            'organization_role' => $this->organizationRole,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->description !== null) {
            $result['description'] = $this->description;
        }

        if ($this->createdByActorId !== null) {
            $result['created_by_actor_id'] = $this->createdByActorId;
        }

        if ($this->updatedByActorId !== null) {
            $result['updated_by_actor_id'] = $this->updatedByActorId;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        if ($this->archivedByActorId !== null) {
            $result['archived_by_actor_id'] = $this->archivedByActorId;
        }

        return array_replace($this->attributes, $result);
    }
}
