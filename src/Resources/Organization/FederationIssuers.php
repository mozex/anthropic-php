<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationIssuersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\FederationIssuerListResponse;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class FederationIssuers implements FederationIssuersContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's federation issuers, a page at a time (`page` takes the last page's `nextPage`):
     * archived ones only with `include_archived`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FederationIssuerListResponse
    {
        $payload = Payload::list('organizations/federation_issuers', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationIssuerListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every federation issuer, page by page: the client follows the cursor until the last page and yields one
     * `FederationIssuerResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationIssuerResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (FederationIssuerListResponse $page): array => $page->data);
    }

    /**
     * Registers an OIDC issuer: `name` (lowercase letters, digits and hyphens, unique in the organization; a duplicate
     * is a 409) and `issuer_url` (the `iss` claim to match, exactly), and optionally `jwks` (how the signing keys are
     * found: `discovery`, the default, `explicit_url` or `inline`), `check_jti` (true by default) and
     * `max_jwt_lifetime_seconds` (1 to 176400, 3600 by default).
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): FederationIssuerResponse
    {
        $payload = Payload::create('organizations/federation_issuers', $parameters);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationIssuerResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a federation issuer, its `pollStatus` included.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/retrieve
     */
    public function retrieve(string $federationIssuerId): FederationIssuerResponse
    {
        $payload = Payload::retrieve('organizations/federation_issuers', $federationIssuerId);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationIssuerResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a federation issuer: `name`, `issuer_url`, `jwks` (replaced whole), `check_jti`,
     * `max_jwt_lifetime_seconds`, and `jwks_polling_disabled` (only `false`, to resume polling Anthropic paused). An
     * archived issuer can't be updated, and one behind a rule whose scope isn't `workspace:developer` or
     * `workspace:inference` takes a Console session.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $federationIssuerId, array $parameters): FederationIssuerResponse
    {
        $payload = Payload::modify('organizations/federation_issuers', $federationIssuerId, $parameters);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationIssuerResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives a federation issuer, and every rule on it stops exchanging tokens. Archiving again answers with the
     * first `archived_at`; an issuer a live rule still references is a 400.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/archive
     */
    public function archive(string $federationIssuerId): FederationIssuerResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/federation_issuers', $federationIssuerId, 'archive'), []);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, check_jti: bool, created_at: string, created_by_actor_id?: string|null, issuer_url: string, jwks: array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}, jwks_polling_disabled_at?: string|null, max_jwt_lifetime_seconds: int|float, name: string, poll_status?: array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}|null, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationIssuerResponse::from($response->data(), $response->meta());
    }
}
