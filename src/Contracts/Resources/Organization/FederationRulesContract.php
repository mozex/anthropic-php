<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Generator;

interface FederationRulesContract
{
    /**
     * Lists the organization's federation rules.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FederationRuleListResponse;

    /**
     * Lists every federation rule, page by page: the client follows the cursor until the last page and yields one
     * `FederationRuleResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Creates a federation rule, binding an issuer's tokens to a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): FederationRuleResponse;

    /**
     * Retrieves a federation rule.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/retrieve
     */
    public function retrieve(string $federationRuleId): FederationRuleResponse;

    /**
     * Updates a federation rule.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $federationRuleId, array $parameters): FederationRuleResponse;

    /**
     * Archives a federation rule.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/archive
     */
    public function archive(string $federationRuleId): FederationRuleResponse;

    /**
     * Lists, adds and removes the workspaces a federation rule is enabled for.
     */
    public function workspaces(): FederationRuleWorkspacesContract;
}
