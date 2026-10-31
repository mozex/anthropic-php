<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The identity an API key acts as: `type` `user_actor` with its `userId` for a personal key, or
 * `service_account_actor` with its `serviceAccountId` for a service account's key.
 */
class ApiKeyPrincipal
{
    /**
     * @param  array{type: string, user_id?: string, service_account_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $userId,
        public readonly ?string $serviceAccountId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, user_id?: string, service_account_id?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['user_id'] ?? null,
            $attributes['service_account_id'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, user_id?: string, service_account_id?: string}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        if ($this->userId !== null) {
            $result['user_id'] = $this->userId;
        }

        if ($this->serviceAccountId !== null) {
            $result['service_account_id'] = $this->serviceAccountId;
        }

        return array_replace($this->attributes, $result);
    }
}
