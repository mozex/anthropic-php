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
 * A page of federation issuers: `nextPage` the cursor the next call takes as `page`, null on the last page.
 *
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}>
 */
class FederationIssuerListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, FederationIssuerResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): FederationIssuerResponse => FederationIssuerResponse::from($result, $meta), $attributes['data']),
            $attributes['next_page'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'data' => array_map(static fn (FederationIssuerResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
