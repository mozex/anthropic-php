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
 * @implements ResponseContract<array{data: array<int, array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}>
 */
class WorkspaceRateLimitListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, WorkspaceRateLimitResponse>  $data
     * @param  array{data: array<int, array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}  $attributes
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
     * @param  array{data: array<int, array{type: string, workspace_id: string, rate_limit_id: string, group: array{type: string, id: string, display_name?: string}, limits: array<int, array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}>, models?: array<int, string>|null, group_type?: string}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): WorkspaceRateLimitResponse => WorkspaceRateLimitResponse::from($result, $meta), $attributes['data']),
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
            'data' => array_map(static fn (WorkspaceRateLimitResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
