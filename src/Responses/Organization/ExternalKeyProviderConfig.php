<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Where an external key lives and how Anthropic reaches it, by `type`: `aws` with `kmsArn` (and `region`, derived
 * from the ARN when it wasn't given; `roleArn` is deprecated and ignored), `gcp` with `keyName` (the Cloud KMS key's
 * full resource name), or `azure` with `vaultUri`, `keyName`, `tenantId` and `clientId` (null for Anthropic's
 * multitenant app). Each field another provider has is null, and none is added by `toArray()`.
 */
class ExternalKeyProviderConfig
{
    /**
     * @param  array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $kmsArn,
        public readonly ?string $region,
        public readonly ?string $roleArn,
        public readonly ?string $keyName,
        public readonly ?string $vaultUri,
        public readonly ?string $tenantId,
        public readonly ?string $clientId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['kms_arn'] ?? null,
            $attributes['region'] ?? null,
            $attributes['role_arn'] ?? null,
            $attributes['key_name'] ?? null,
            $attributes['vault_uri'] ?? null,
            $attributes['tenant_id'] ?? null,
            $attributes['client_id'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->kmsArn !== null) {
            $result['kms_arn'] = $this->kmsArn;
        }

        if ($this->region !== null) {
            $result['region'] = $this->region;
        }

        if ($this->roleArn !== null) {
            $result['role_arn'] = $this->roleArn;
        }

        if ($this->keyName !== null) {
            $result['key_name'] = $this->keyName;
        }

        if ($this->vaultUri !== null) {
            $result['vault_uri'] = $this->vaultUri;
        }

        if ($this->tenantId !== null) {
            $result['tenant_id'] = $this->tenantId;
        }

        if ($this->clientId !== null) {
            $result['client_id'] = $this->clientId;
        }

        return array_replace($this->attributes, $result);
    }
}
