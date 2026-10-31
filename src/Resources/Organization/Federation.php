<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationContract;
use Anthropic\Resources\Concerns\Transportable;

class Federation implements FederationContract
{
    use Transportable;

    /**
     * Lists, creates, retrieves, updates and archives the organization's federation issuers: the OIDC identity
     * providers whose tokens a federation rule can accept.
     */
    public function issuers(): FederationIssuers
    {
        return new FederationIssuers($this->transporter);
    }

    /**
     * Lists, creates, retrieves, updates and archives the organization's federation rules; `workspaces()` on it
     * reaches the workspaces a rule is enabled for.
     */
    public function rules(): FederationRules
    {
        return new FederationRules($this->transporter);
    }
}
