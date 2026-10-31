<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\FederationIssuerListResponse;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Generator;

interface FederationIssuersContract
{
    /**
     * Lists the organization's federation issuers.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FederationIssuerListResponse;

    /**
     * Lists every federation issuer, page by page: the client follows the cursor until the last page and yields one
     * `FederationIssuerResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationIssuerResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Registers an OIDC issuer the organization trusts for workload identity federation.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): FederationIssuerResponse;

    /**
     * Retrieves a federation issuer.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/retrieve
     */
    public function retrieve(string $federationIssuerId): FederationIssuerResponse;

    /**
     * Updates a federation issuer.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $federationIssuerId, array $parameters): FederationIssuerResponse;

    /**
     * Archives a federation issuer.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/issuers/archive
     */
    public function archive(string $federationIssuerId): FederationIssuerResponse;
}
