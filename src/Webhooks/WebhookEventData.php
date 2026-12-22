<?php

declare(strict_types=1);

namespace Anthropic\Webhooks;

/**
 * What a webhook event is about: `type` (`session.status_idled`, `user_profile.enforcement_action_opened`, ...) and
 * `id`, the ID of the resource the type's prefix names, from the payload's `id` or, since the API deprecates that field,
 * from the one that replaces it (`session_id`, `user_profile_id`, ...). The other fields come with the types that have
 * them: `workspaceId` with every workspace's resource, each resource's own ID, `sessionThreadId` with the
 * `session.thread_*` events, `vaultId` with the `vault_credential.*` events too, `enforcementActionId` with the
 * `user_profile.enforcement_action_*` events; null otherwise, and when the payload holds anything but text there.
 */
class WebhookEventData
{
    /**
     * @param  array{type: string, id?: string, organization_id?: string, workspace_id?: string, session_id?: string, session_thread_id?: string, agent_id?: string, vault_id?: string, vault_credential_id?: string, deployment_id?: string, deployment_run_id?: string, environment_id?: string, memory_store_id?: string, user_profile_id?: string, enforcement_action_id?: string, external_key_id?: string, external_storage_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly ?string $organizationId,
        public readonly ?string $workspaceId,
        public readonly ?string $sessionId,
        public readonly ?string $sessionThreadId,
        public readonly ?string $agentId,
        public readonly ?string $vaultId,
        public readonly ?string $vaultCredentialId,
        public readonly ?string $deploymentId,
        public readonly ?string $deploymentRunId,
        public readonly ?string $environmentId,
        public readonly ?string $memoryStoreId,
        public readonly ?string $userProfileId,
        public readonly ?string $enforcementActionId,
        public readonly ?string $externalKeyId,
        public readonly ?string $externalStorageId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, id?: string, organization_id?: string, workspace_id?: string, session_id?: string, session_thread_id?: string, agent_id?: string, vault_id?: string, vault_credential_id?: string, deployment_id?: string, deployment_run_id?: string, environment_id?: string, memory_store_id?: string, user_profile_id?: string, enforcement_action_id?: string, external_key_id?: string, external_storage_id?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            // `vault_credential.archived` carries its vault's ID too, so the prefix picks the field
            self::text($attributes, 'id') ?? self::text($attributes, explode('.', $attributes['type'], 2)[0].'_id'),
            self::text($attributes, 'organization_id'),
            self::text($attributes, 'workspace_id'),
            self::text($attributes, 'session_id'),
            self::text($attributes, 'session_thread_id'),
            self::text($attributes, 'agent_id'),
            self::text($attributes, 'vault_id'),
            self::text($attributes, 'vault_credential_id'),
            self::text($attributes, 'deployment_id'),
            self::text($attributes, 'deployment_run_id'),
            self::text($attributes, 'environment_id'),
            self::text($attributes, 'memory_store_id'),
            self::text($attributes, 'user_profile_id'),
            self::text($attributes, 'enforcement_action_id'),
            self::text($attributes, 'external_key_id'),
            self::text($attributes, 'external_storage_id'),
            $attributes,
        );
    }

    /**
     * The data as it came, every key kept and none added.
     *
     * @return array{type: string, id?: string, organization_id?: string, workspace_id?: string, session_id?: string, session_thread_id?: string, agent_id?: string, vault_id?: string, vault_credential_id?: string, deployment_id?: string, deployment_run_id?: string, environment_id?: string, memory_store_id?: string, user_profile_id?: string, enforcement_action_id?: string, external_key_id?: string, external_storage_id?: string}
     */
    public function toArray(): array
    {
        return $this->attributes;
    }

    /**
     * A field's text, or null: a signed event is never refused for a field that came some other way.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    private static function text(array $attributes, string $key): ?string
    {
        $value = $attributes[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
