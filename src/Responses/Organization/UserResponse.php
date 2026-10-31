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
 * A member of the organization: `role` their organization role (`user`, `claude_code_user`, `developer`, `billing` or
 * `admin` in a Console organization, `user`, `managed`, `membership_admin`, `owner` or `primary_owner` in a Claude
 * Enterprise one), `addedAt` when they joined.
 *
 * @implements ResponseContract<array{id: string, type: string, added_at: string, email: string, name: string, role: string}>
 */
class UserResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, added_at: string, email: string, name: string, role: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, added_at: string, email: string, name: string, role: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $email,
        public readonly string $name,
        public readonly string $role,
        public readonly string $addedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, added_at: string, email: string, name: string, role: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['email'],
            $attributes['name'],
            $attributes['role'],
            $attributes['added_at'],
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
            'email' => $this->email,
            'name' => $this->name,
            'role' => $this->role,
            'added_at' => $this->addedAt,
        ]);
    }
}
