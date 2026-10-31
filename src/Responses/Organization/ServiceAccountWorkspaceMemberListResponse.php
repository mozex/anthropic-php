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
 * A page of service account memberships, a service account's workspaces or a workspace's service accounts: `nextPage`
 * the cursor the next call takes as `page`, null on the last page.
 *
 * @implements ResponseContract<array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}>
 */
class ServiceAccountWorkspaceMemberListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, ServiceAccountWorkspaceMemberResponse>  $data
     * @param  array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}  $attributes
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
     * @param  array{data: array<int, array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): ServiceAccountWorkspaceMemberResponse => ServiceAccountWorkspaceMemberResponse::from($result, $meta), $attributes['data']),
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
            'data' => array_map(static fn (ServiceAccountWorkspaceMemberResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
