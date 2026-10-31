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
 * A user profile: `externalUserDetails` what the platform said about the end customer, `enforcementStatus`
 * (`unrestricted`, `pending`, `restricted` or `banned`) and `enforcementActions` what Anthropic has open on them, and
 * `programs` their standing in Anthropic's programs (`cyber`, `efs`). The fields a legacy `user-profiles-` beta leaves
 * out are null.
 *
 * @implements ResponseContract<array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>
 */
class UserProfileResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<string, string>  $metadata
     * @param  array<int, EnforcementAction>|null  $enforcementActions
     * @param  array<string, mixed>|null  $programs
     * @param  array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly ?string $accessType,
        public readonly ?string $name,
        public readonly ?ExternalUserDetails $externalUserDetails,
        public readonly array $metadata,
        public readonly ?string $enforcementStatus,
        public readonly ?array $enforcementActions,
        public readonly ?array $programs,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['access_type'] ?? null,
            $attributes['name'],
            isset($attributes['external_user_details']) ? ExternalUserDetails::from($attributes['external_user_details']) : null,
            $attributes['metadata'],
            $attributes['enforcement_status'] ?? null,
            isset($attributes['enforcement_actions']) ? array_map(EnforcementAction::from(...), $attributes['enforcement_actions']) : null,
            $attributes['programs'] ?? null,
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
        $result = [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'metadata' => $this->metadata,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a legacy beta leaves them out
        if ($this->accessType !== null) {
            $result['access_type'] = $this->accessType;
        }

        if ($this->externalUserDetails !== null) {
            $result['external_user_details'] = $this->externalUserDetails->toArray();
        }

        if ($this->enforcementStatus !== null) {
            $result['enforcement_status'] = $this->enforcementStatus;
        }

        if ($this->enforcementActions !== null) {
            $result['enforcement_actions'] = array_map(static fn (EnforcementAction $action): array => $action->toArray(), $this->enforcementActions);
        }

        if ($this->programs !== null) {
            $result['programs'] = $this->programs;
        }

        return array_replace($this->attributes, $result);
    }
}
