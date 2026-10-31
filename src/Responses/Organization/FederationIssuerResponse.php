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
 * A federation issuer (`fdis_...`), an OIDC identity provider the organization trusts: `issuerUrl` the `iss` claim a
 * token has to carry exactly, `jwks` how its signing keys are found (a `FederationIssuerJwks`), `checkJti` whether a
 * token's `jti` is accepted only once, `maxJwtLifetimeSeconds` the longest `iat` to `exp` spread it accepts.
 * `pollStatus` (a `FederationIssuerPollStatus`, usually null for inline keys) is how Anthropic's polling of the keys
 * stands, and `jwksPollingDisabledAt` when it paused that polling after repeated failures. `archivedAt` is null until
 * it's archived, and each `...ActorId` is the `user_` or `svac_` ID of who created, last updated or archived it. A
 * nullable field is re-serialized only when not null, so a null the API sent stays as it came and none is added.
 *
 * @implements ResponseContract<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>
 */
class FederationIssuerResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly string $issuerUrl,
        public readonly FederationIssuerJwks $jwks,
        public readonly bool $checkJti,
        public readonly int|float $maxJwtLifetimeSeconds,
        public readonly ?FederationIssuerPollStatus $pollStatus,
        public readonly ?string $jwksPollingDisabledAt,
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
     * @param  array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['issuer_url'],
            FederationIssuerJwks::from($attributes['jwks']),
            $attributes['check_jti'],
            $attributes['max_jwt_lifetime_seconds'],
            isset($attributes['poll_status']) ? FederationIssuerPollStatus::from($attributes['poll_status']) : null,
            $attributes['jwks_polling_disabled_at'] ?? null,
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
            'issuer_url' => $this->issuerUrl,
            'jwks' => $this->jwks->toArray(),
            'check_jti' => $this->checkJti,
            'max_jwt_lifetime_seconds' => $this->maxJwtLifetimeSeconds,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->pollStatus !== null) {
            $result['poll_status'] = $this->pollStatus->toArray();
        }

        if ($this->jwksPollingDisabledAt !== null) {
            $result['jwks_polling_disabled_at'] = $this->jwksPollingDisabledAt;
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
