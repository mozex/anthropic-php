<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationContract;
use Anthropic\Resources\Organization\Federation;
use Anthropic\Testing\Resources\Concerns\Testable;

class FederationTestResource implements FederationContract
{
    use Testable;

    protected function resource(): string
    {
        return Federation::class;
    }

    public function issuers(): FederationIssuersTestResource
    {
        return new FederationIssuersTestResource($this->fake);
    }

    public function rules(): FederationRulesTestResource
    {
        return new FederationRulesTestResource($this->fake);
    }
}
