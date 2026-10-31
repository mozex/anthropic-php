<?php

declare(strict_types=1);

namespace Anthropic\Responses\UserProfiles;

/**
 * What the platform said about the end customer a profile represents, every field null until it's set.
 */
class ExternalUserDetails
{
    /**
     * @param  array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}  $attributes
     */
    private function __construct(
        public readonly ?string $accountStatus,
        public readonly ?string $country,
        public readonly ?string $emailHash,
        public readonly ?string $entityType,
        public readonly ?string $nameHash,
        public readonly ?string $onboardedAt,
        public readonly ?string $referenceId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['account_status'],
            $attributes['country'],
            $attributes['email_hash'],
            $attributes['entity_type'],
            $attributes['name_hash'],
            $attributes['onboarded_at'],
            $attributes['reference_id'],
            $attributes,
        );
    }

    /**
     * @return array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'account_status' => $this->accountStatus,
            'country' => $this->country,
            'email_hash' => $this->emailHash,
            'entity_type' => $this->entityType,
            'name_hash' => $this->nameHash,
            'onboarded_at' => $this->onboardedAt,
            'reference_id' => $this->referenceId,
        ]);
    }
}
