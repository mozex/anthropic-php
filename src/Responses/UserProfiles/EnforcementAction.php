<?php

declare(strict_types=1);

namespace Anthropic\Responses\UserProfiles;

/**
 * An enforcement action open on a user profile: `type` `restriction` or `ban`, `reason` why, `action` `verify` when
 * the end customer can clear it with an identity check (else null), `expiresAt` when it ends on its own (else null).
 */
class EnforcementAction
{
    /**
     * @param  array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly ?string $action,
        public readonly ?string $expiresAt,
        public readonly string $openedAt,
        public readonly string $reason,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['id'],
            $attributes['action'],
            $attributes['expires_at'],
            $attributes['opened_at'],
            $attributes['reason'],
            $attributes,
        );
    }

    /**
     * @return array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'type' => $this->type,
            'id' => $this->id,
            'action' => $this->action,
            'expires_at' => $this->expiresAt,
            'opened_at' => $this->openedAt,
            'reason' => $this->reason,
        ]);
    }
}
