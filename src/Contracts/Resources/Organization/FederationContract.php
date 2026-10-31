<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

interface FederationContract
{
    /**
     * Lists, creates, retrieves, updates and archives the organization's federation issuers.
     */
    public function issuers(): FederationIssuersContract;

    /**
     * Lists, creates, retrieves, updates and archives the organization's federation rules, and reaches the
     * workspaces they're enabled for.
     */
    public function rules(): FederationRulesContract;
}
