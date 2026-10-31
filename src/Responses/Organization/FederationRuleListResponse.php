<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Organization\Fakeable;

/**
 * A page of federation rules: `nextPage` the cursor the next call takes as `page`, null on the last page.
 *
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>, next_page: ?string}>
 */
class FederationRuleListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, FederationRuleResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{id: string, type: string, applies_to_all_workspaces: bool, archived_at?: string|null, archived_by_actor_id?: string|null, attributes?: array<string, string>|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, issuer_id: string, issuer_name?: string|null, match: array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}, name: string, oauth_scope: string, target: array{type: string, service_account_id?: string, service_account_name?: string|null}, token_lifetime_seconds: int|float, updated_at: string, updated_by_actor_id?: string|null, workspace_id?: string|null, workspace_ids?: array<int, string>}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): FederationRuleResponse => FederationRuleResponse::from($result, $meta), $attributes['data']),
            $attributes['next_page'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'data' => array_map(static fn (FederationRuleResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
