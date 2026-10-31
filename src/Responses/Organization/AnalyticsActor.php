<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The identity usage or cost is attributed to, by `type`: a `user_actor` (`userId`, `emailAddress`, `name`, and
 * `deleted` for a user whose account was deleted or who left the organization), a `service_account_actor`
 * (`serviceAccountId`), a `federated_actor` (a cloud platform's identity: `provider` and `subject`), or an `api_actor`
 * (`apiKeyId`, a key not linked to any identity). The fields of the other types are null. A deleted account's
 * `emailAddress` is null, and its `name` reads `Deleted User`.
 */
class AnalyticsActor
{
    /**
     * @param  array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $userId,
        public readonly ?string $emailAddress,
        public readonly ?string $name,
        public readonly ?bool $deleted,
        public readonly ?string $serviceAccountId,
        public readonly ?AnalyticsActorProvider $provider,
        public readonly ?string $subject,
        public readonly ?string $apiKeyId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['user_id'] ?? null,
            $attributes['email_address'] ?? null,
            $attributes['name'] ?? null,
            $attributes['deleted'] ?? null,
            $attributes['service_account_id'] ?? null,
            isset($attributes['provider']) ? AnalyticsActorProvider::from($attributes['provider']) : null,
            $attributes['subject'] ?? null,
            $attributes['api_key_id'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, deleted?: bool, email_address?: string|null, name?: string|null, user_id?: string, service_account_id?: string, provider?: array{type: string, account_id?: string, signed_principal?: string, subscription_id?: string, project_number?: string, issuer?: string|null}, subject?: string|null, api_key_id?: string}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        // each only when it has a value: another actor type's fields stay out, and a null the API sent stays as it came
        $fields = [
            'user_id' => $this->userId,
            'email_address' => $this->emailAddress,
            'name' => $this->name,
            'deleted' => $this->deleted,
            'service_account_id' => $this->serviceAccountId,
            'subject' => $this->subject,
            'api_key_id' => $this->apiKeyId,
        ];

        foreach ($fields as $key => $value) {
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        if ($this->provider !== null) {
            $result['provider'] = $this->provider->toArray();
        }

        return array_replace($this->attributes, $result);
    }
}
