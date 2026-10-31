<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The trusted provider that asserted a federated actor's identity: `type` `aws` (with `accountId` and
 * `signedPrincipal`), `azure` (with `subscriptionId`), `gcp` (with `projectNumber`) or `oidc` (with `issuer`, the
 * federation issuer's URL, which can be null).
 */
class AnalyticsActorProvider
{
    /**
     * @param  array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $accountId,
        public readonly ?string $signedPrincipal,
        public readonly ?string $subscriptionId,
        public readonly ?string $projectNumber,
        public readonly ?string $issuer,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['account_id'] ?? null,
            $attributes['signed_principal'] ?? null,
            $attributes['subscription_id'] ?? null,
            $attributes['project_number'] ?? null,
            $attributes['issuer'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        // each only when it has a value: a field of another provider type stays out, and a null issuer stays as it came
        $fields = [
            'account_id' => $this->accountId,
            'signed_principal' => $this->signedPrincipal,
            'subscription_id' => $this->subscriptionId,
            'project_number' => $this->projectNumber,
            'issuer' => $this->issuer,
        ];

        foreach ($fields as $key => $value) {
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        return array_replace($this->attributes, $result);
    }
}
