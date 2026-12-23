<?php

declare(strict_types=1);

namespace Anthropic\Responses\UserProfiles;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\UserProfiles\Fakeable;

/**
 * The profile's ID is `$userProfileId`; `$id` is the name the API deprecates for it, and either is read from the other when an answer has
 * one of them only.
 *
 * @implements ResponseContract<array{id: string, type: string, user_profile_id?: string}>
 */
class DeletedUserProfileResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, user_profile_id?: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id?: string, type: string, user_profile_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $userProfileId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id?: string, type: string, user_profile_id?: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'] ?? $attributes['user_profile_id'] ?? '',
            $attributes['type'],
            $attributes['user_profile_id'] ?? $attributes['id'] ?? '',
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
        ]);
    }
}
