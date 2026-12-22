<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationRuleWorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedFederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class FederationRuleWorkspaces implements FederationRuleWorkspacesContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the workspaces a federation rule is explicitly enabled for, all in one answer: the API takes `limit` and
     * `page` but ignores them, and `nextPage` is always null. A rule enabled through `applies_to_all_workspaces` or
     * its legacy `workspace_id` says so on the rule itself.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $federationRuleId, array $parameters = []): FederationRuleWorkspaceListResponse
    {
        $payload = Payload::list(ResourceUri::path('organizations/federation_rules', $federationRuleId, 'workspaces'), $parameters);

        /** @var Response<array{data: array<int, array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleWorkspaceListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every workspace a federation rule is enabled for, page by page: the client follows the cursor until the
     * last page and yields one `FederationRuleWorkspaceResponse` at a time. Nothing is requested until you loop over
     * it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleWorkspaceResponse, mixed, void>
     */
    public function iterate(string $federationRuleId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): FederationRuleWorkspaceListResponse => $this->list($federationRuleId, $parameters), fn (FederationRuleWorkspaceListResponse $page): array => $page->data);
    }

    /**
     * Enables a federation rule for a workspace: `workspace_id`. It's idempotent, an archived rule is a 400, and the
     * rule's service account has to be a member of the workspace before a token exchange into it succeeds (every
     * service account is one of the Default Workspace).
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $federationRuleId, array $parameters): FederationRuleWorkspaceResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/federation_rules', $federationRuleId, 'workspaces'), $parameters);

        /** @var Response<array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleWorkspaceResponse::from($response->data(), $response->meta());
    }

    /**
     * Disables a federation rule for a workspace. It's idempotent, so it answers the same when the rule wasn't enabled
     * there.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/workspaces/remove
     */
    public function remove(string $federationRuleId, string $workspaceId): DeletedFederationRuleWorkspaceResponse
    {
        $payload = Payload::delete(ResourceUri::path('organizations/federation_rules', $federationRuleId, 'workspaces'), $workspaceId);

        /** @var Response<array{type: string, federation_rule_id: string, workspace_id: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedFederationRuleWorkspaceResponse::from($response->data(), $response->meta());
    }
}
