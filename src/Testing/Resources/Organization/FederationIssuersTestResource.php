<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationIssuersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\FederationIssuers;
use Anthropic\Responses\Organization\FederationIssuerListResponse;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class FederationIssuersTestResource implements FederationIssuersContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return FederationIssuers::class;
    }

    public function list(array $parameters = []): FederationIssuerListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function create(array $parameters): FederationIssuerResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $federationIssuerId): FederationIssuerResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $federationIssuerId, array $parameters): FederationIssuerResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $federationIssuerId): FederationIssuerResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
