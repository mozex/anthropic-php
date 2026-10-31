<?php

declare(strict_types=1);

namespace Anthropic\Webhooks;

/**
 * What a webhook event is about: `type` (`session.status_idled`, `user_profile.enforcement_action_opened`, ...) and
 * `id`, the resource's ID. The other fields come with the types that have them: `workspaceId` with every workspace's
 * resource, `sessionThreadId` with the `session.thread_*` events, `vaultId` with the `vault_credential.*` events,
 * `enforcementActionId` with the `user_profile.*` events; null otherwise.
 */
class WebhookEventData
{
    /**
     * @param  array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly ?string $organizationId,
        public readonly ?string $workspaceId,
        public readonly ?string $sessionThreadId,
        public readonly ?string $vaultId,
        public readonly ?string $enforcementActionId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['id'],
            $attributes['organization_id'] ?? null,
            $attributes['workspace_id'] ?? null,
            $attributes['session_thread_id'] ?? null,
            $attributes['vault_id'] ?? null,
            $attributes['enforcement_action_id'] ?? null,
            $attributes,
        );
    }

    /**
     * The data as it came, every key kept.
     *
     * @return array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, ['type' => $this->type, 'id' => $this->id]);
    }
}
