<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Who used Claude Code: `type` `user_actor` with the `emailAddress` of a user who signed in through OAuth, or
 * `api_actor` with the `apiKeyName` of the API key it ran with.
 */
class ClaudeCodeActor
{
    /**
     * @param  array{type: string, email_address?: string, api_key_name?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $emailAddress,
        public readonly ?string $apiKeyName,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, email_address?: string, api_key_name?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['email_address'] ?? null,
            $attributes['api_key_name'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, email_address?: string, api_key_name?: string}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        if ($this->emailAddress !== null) {
            $result['email_address'] = $this->emailAddress;
        }

        if ($this->apiKeyName !== null) {
            $result['api_key_name'] = $this->apiKeyName;
        }

        return array_replace($this->attributes, $result);
    }
}
