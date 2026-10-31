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
 * The workspaces a federation rule is explicitly enabled for, all of them: the API ignores `limit` and `page` here,
 * and `nextPage` is always null.
 *
 * @implements ResponseContract<array{data: array<int, array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>, next_page: ?string}>
 */
class FederationRuleWorkspaceListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, FederationRuleWorkspaceResponse>  $data
     * @param  array{data: array<int, array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>, next_page: ?string}  $attributes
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
     * @param  array{data: array<int, array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): FederationRuleWorkspaceResponse => FederationRuleWorkspaceResponse::from($result, $meta), $attributes['data']),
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
            'data' => array_map(static fn (FederationRuleWorkspaceResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
