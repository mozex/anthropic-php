<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\FederationRulesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use ArrayObject;
use Generator;

class FederationRules implements FederationRulesContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's federation rules, a page at a time (`page` takes the last page's `nextPage`):
     * `issuer_id` keeps one issuer's, and archived ones come only with `include_archived`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FederationRuleListResponse
    {
        $payload = Payload::list('organizations/federation_rules', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every federation rule, page by page: the client follows the cursor until the last page and yields one
     * `FederationRuleResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FederationRuleResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (FederationRuleListResponse $page): array => $page->data);
    }

    /**
     * Creates a federation rule: `name`, `issuer_id`, `match` (at least one of `subject_prefix`, `claims` or
     * `condition`), `target` (the service account its tokens act as), `oauth_scope` (`workspace:developer` or
     * `workspace:inference` with an OAuth token), and `workspace_id` unless `applies_to_all_workspaces` is true;
     * optionally `description` and `token_lifetime_seconds` (60 to 86400, 3600 by default). An empty `match`,
     * `match.claims` or `attributes` goes out as `{}`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): FederationRuleResponse
    {
        $payload = Payload::create('organizations/federation_rules', self::withObjects($parameters));

        /** @var Response<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a federation rule.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/retrieve
     */
    public function retrieve(string $federationRuleId): FederationRuleResponse
    {
        $payload = Payload::retrieve('organizations/federation_rules', $federationRuleId);

        /** @var Response<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a federation rule: `match` and `target` are replaced whole, `description` `null` clears it, and
     * `workspace_id` replaces a rule's single workspace (a rule enabled for more is a 400). `issuer_id` can't change,
     * an archived rule can't be updated, and on a well-known shared issuer a rule whose stored `match` doesn't pin
     * the tenant needs a conforming `match` with any update.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $federationRuleId, array $parameters): FederationRuleResponse
    {
        $payload = Payload::modify('organizations/federation_rules', $federationRuleId, self::withObjects($parameters));

        /** @var Response<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives a federation rule: its token exchange stops at once, and its `workspace_id` and `workspace_ids` are
     * emptied. Tokens it already minted last until they expire, and archiving again answers with the first
     * `archived_at`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/federation/rules/archive
     */
    public function archive(string $federationRuleId): FederationRuleResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/federation_rules', $federationRuleId, 'archive'), []);

        /** @var Response<array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}> $response */
        $response = $this->transporter->requestObject($payload);

        return FederationRuleResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists, adds and removes the workspaces a federation rule is enabled for, each call taking the rule's ID.
     */
    public function workspaces(): FederationRuleWorkspaces
    {
        return new FederationRuleWorkspaces($this->transporter);
    }

    /**
     * The parameters with an empty `match`, `match.claims` or `attributes` as an object: a literal `[]` would encode
     * as a list, where the API takes a map (the reference's own create sends `"match": {}`).
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withObjects(array $parameters): array
    {
        if (is_array($parameters['match'] ?? null) && ($parameters['match']['claims'] ?? null) === []) {
            $parameters['match']['claims'] = new ArrayObject;
        }

        foreach (['match', 'attributes'] as $key) {
            if (($parameters[$key] ?? null) === []) {
                $parameters[$key] = new ArrayObject;
            }
        }

        return $parameters;
    }
}
