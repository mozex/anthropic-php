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
 * An external key: a customer-managed encryption key the organization registered, `id` an `ekey_` ID (on Claude
 * Platform on AWS, the KMS key's ARN). `providerConfig` (an `ExternalKeyProviderConfig`) says where the key lives,
 * `attachment` (an `ExternalKeyAttachment`) whether a workspace uses it, `geo` the region that runs its encrypt and
 * decrypt round trips, and `userProfileId` the user profile it's bound to for good (null when it's bound to none).
 * `displayName` is null when none was set. Both nullable fields are re-serialized only when not null, so a null the
 * API sent stays as it came and none is added.
 *
 * @implements ResponseContract<array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>
 */
class ExternalKeyResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly ?string $displayName,
        public readonly ExternalKeyProviderConfig $providerConfig,
        public readonly ExternalKeyAttachment $attachment,
        public readonly string $geo,
        public readonly ?string $userProfileId,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['display_name'] ?? null,
            ExternalKeyProviderConfig::from($attributes['provider_config']),
            ExternalKeyAttachment::from($attributes['attachment']),
            $attributes['geo'],
            $attributes['user_profile_id'] ?? null,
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
            'provider_config' => $this->providerConfig->toArray(),
            'attachment' => $this->attachment->toArray(),
            'geo' => $this->geo,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->displayName !== null) {
            $result['display_name'] = $this->displayName;
        }

        if ($this->userProfileId !== null) {
            $result['user_profile_id'] = $this->userProfileId;
        }

        return array_replace($this->attributes, $result);
    }
}
