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
 * @implements ResponseContract<array{data: array<int, array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>, next_page: ?string}>
 */
class UserProfileListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, UserProfileResponse>  $data
     * @param  array{data: array<int, array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): UserProfileResponse => UserProfileResponse::from($result, $meta), $attributes['data']),
            $attributes['next_page'],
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
            'data' => array_map(static fn (UserProfileResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
