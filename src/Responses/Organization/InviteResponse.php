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
 * An invite to join the organization: `status` `pending`, `accepted`, `expired` or `deleted`, `role` the organization
 * role the user gets, and `rbacGroupIds` the RBAC groups a Claude Enterprise organization puts them in (`[]` when
 * none). `acceptedAt` is null until it's accepted.
 *
 * @implements ResponseContract<array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}>
 */
class InviteResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, string>  $rbacGroupIds
     * @param  array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $email,
        public readonly string $role,
        public readonly string $status,
        public readonly array $rbacGroupIds,
        public readonly string $invitedAt,
        public readonly string $expiresAt,
        public readonly ?string $acceptedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['email'],
            $attributes['role'],
            $attributes['status'],
            $attributes['rbac_group_ids'] ?? [],
            $attributes['invited_at'],
            $attributes['expires_at'],
            $attributes['accepted_at'] ?? null,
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
            'email' => $this->email,
            'role' => $this->role,
            'status' => $this->status,
            'invited_at' => $this->invitedAt,
            'expires_at' => $this->expiresAt,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->rbacGroupIds !== []) {
            $result['rbac_group_ids'] = $this->rbacGroupIds;
        }

        if ($this->acceptedAt !== null) {
            $result['accepted_at'] = $this->acceptedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
