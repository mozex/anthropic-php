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
 * A federation rule (`fdrl_...`): tokens from the issuer `issuerId` (`issuerName` its name when read) that pass
 * `match` (a `FederationRuleMatch`) are exchanged for an access token acting as `target` (a `FederationRuleTarget`),
 * with the scopes in `oauthScope`, lasting up to `tokenLifetimeSeconds`. It mints in each workspace of
 * `workspaceIds`, in every one when `appliesToAllWorkspaces`, or, for an older rule, in its legacy `workspaceId`;
 * `workspaceIds` is `[]` when the payload has none, and re-serialized only when not empty. `archivedAt` is null until
 * it's archived, and each `...ActorId` is the `user_` or `svac_` ID of who created, last updated or archived it.
 *
 * The rule's own `attributes` field (CEL expressions, which the API doesn't support yet and sends as null) has no
 * property, since `$attributes` holds the payload: read it as `$rule['attributes']`. A nullable field is
 * re-serialized only when not null, so a null the API sent stays as it came and none is added.
 *
 * @implements ResponseContract<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>
 */
class FederationRuleResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, string>  $workspaceIds
     * @param  array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $issuerId,
        public readonly ?string $issuerName,
        public readonly FederationRuleMatch $match,
        public readonly FederationRuleTarget $target,
        public readonly string $oauthScope,
        public readonly int|float $tokenLifetimeSeconds,
        public readonly bool $appliesToAllWorkspaces,
        public readonly array $workspaceIds,
        public readonly ?string $workspaceId,
        public readonly string $createdAt,
        public readonly ?string $createdByActorId,
        public readonly string $updatedAt,
        public readonly ?string $updatedByActorId,
        public readonly ?string $archivedAt,
        public readonly ?string $archivedByActorId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['description'] ?? null,
            $attributes['issuer_id'],
            $attributes['issuer_name'] ?? null,
            FederationRuleMatch::from($attributes['match']),
            FederationRuleTarget::from($attributes['target']),
            $attributes['oauth_scope'],
            $attributes['token_lifetime_seconds'],
            $attributes['applies_to_all_workspaces'],
            $attributes['workspace_ids'] ?? [],
            $attributes['workspace_id'] ?? null,
            $attributes['created_at'],
            $attributes['created_by_actor_id'] ?? null,
            $attributes['updated_at'],
            $attributes['updated_by_actor_id'] ?? null,
            $attributes['archived_at'] ?? null,
            $attributes['archived_by_actor_id'] ?? null,
            $meta,
            $attributes,
        );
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
            'issuer_id' => $this->issuerId,
            'match' => $this->match->toArray(),
            'target' => $this->target->toArray(),
            'oauth_scope' => $this->oauthScope,
            'token_lifetime_seconds' => $this->tokenLifetimeSeconds,
            'applies_to_all_workspaces' => $this->appliesToAllWorkspaces,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->description !== null) {
            $result['description'] = $this->description;
        }

        if ($this->issuerName !== null) {
            $result['issuer_name'] = $this->issuerName;
        }

        if ($this->workspaceIds !== []) {
            $result['workspace_ids'] = $this->workspaceIds;
        }

        if ($this->workspaceId !== null) {
            $result['workspace_id'] = $this->workspaceId;
        }

        if ($this->createdByActorId !== null) {
            $result['created_by_actor_id'] = $this->createdByActorId;
        }

        if ($this->updatedByActorId !== null) {
            $result['updated_by_actor_id'] = $this->updatedByActorId;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        if ($this->archivedByActorId !== null) {
            $result['archived_by_actor_id'] = $this->archivedByActorId;
        }

        return array_replace($this->attributes, $result);
    }
}
