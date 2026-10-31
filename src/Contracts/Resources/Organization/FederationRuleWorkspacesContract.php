<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedFederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Generator;

interface FederationRuleWorkspacesContract
{
    /**
     * Lists the workspaces a federation rule is enabled for.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $federationRuleId, array $parameters = []): FederationRuleWorkspaceListResponse;

    /**
     * Lists every workspace a federation rule is enabled for, page by page: the client follows the cursor until the
     * last page and yields one `FederationRuleWorkspaceResponse` at a time. Nothing is requested until you loop over
     * it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleWorkspaceResponse, mixed, void>
     */
    public function iterate(string $federationRuleId, array $parameters = []): Generator;

    /**
     * Enables a federation rule for a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $federationRuleId, array $parameters): FederationRuleWorkspaceResponse;

    /**
     * Disables a federation rule for a workspace.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/remove
     */
    public function remove(string $federationRuleId, string $workspaceId): DeletedFederationRuleWorkspaceResponse;
}
