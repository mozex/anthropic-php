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
 * An API key: `status` `active`, `inactive`, `archived` or `expired`, `scope` where it belongs (a workspace, or the
 * organization), `principal` the user or service account it acts as (null for a workspace or Admin API key), `createdBy`
 * who made it (null when that isn't recorded), `expiresAt` null when it never expires. `keyType` is `user` or
 * `service_account` (it acts as its `principal`), `legacy_workspace`, or `legacy_admin` for an Admin API key.
 * `2023-06-01` also sends a top-level `workspace_id`, which `2026-10-21` drops; it stays in `toArray()`, and
 * `workspaceId()` reads `scope` instead.
 *
 * @implements ResponseContract<array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>
 */
class ApiKeyResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly string $status,
        public readonly ?ApiKeyScope $scope,
        public readonly ?ApiKeyPrincipal $principal,
        public readonly ?ApiKeyCreatedBy $createdBy,
        public readonly ?string $partialKeyHint,
        public readonly string $createdAt,
        public readonly ?string $expiresAt,
        public readonly ?string $keyType,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['status'],
            isset($attributes['scope']) ? ApiKeyScope::from($attributes['scope']) : null,
            isset($attributes['principal']) ? ApiKeyPrincipal::from($attributes['principal']) : null,
            isset($attributes['created_by']) ? ApiKeyCreatedBy::from($attributes['created_by']) : null,
            $attributes['partial_key_hint'] ?? null,
            $attributes['created_at'],
            $attributes['expires_at'] ?? null,
            $attributes['key_type'] ?? null,
            $meta,
            $attributes,
        );
    }

    /**
     * The workspace the key belongs to, read from `scope`: the workspace's own ID, the Default Workspace's included,
     * or null for a key scoped to the organization. Never the top-level `workspace_id` of `2023-06-01`, which is null
     * for a key in the Default Workspace.
     */
    public function workspaceId(): ?string
    {
        return $this->scope?->workspaceId;
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'status' => $this->status,
            'created_at' => $this->createdAt,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->scope !== null) {
            $result['scope'] = $this->scope->toArray();
        }

        if ($this->principal !== null) {
            $result['principal'] = $this->principal->toArray();
        }

        if ($this->createdBy !== null) {
            $result['created_by'] = $this->createdBy->toArray();
        }

        if ($this->partialKeyHint !== null) {
            $result['partial_key_hint'] = $this->partialKeyHint;
        }

        if ($this->expiresAt !== null) {
            $result['expires_at'] = $this->expiresAt;
        }

        if ($this->keyType !== null) {
            $result['key_type'] = $this->keyType;
        }

        return array_replace($this->attributes, $result);
    }
}
