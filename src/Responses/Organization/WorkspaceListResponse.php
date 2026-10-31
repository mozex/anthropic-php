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
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}>
 */
class WorkspaceListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, WorkspaceResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $firstId,
        public readonly ?string $lastId,
        public readonly bool $hasMore,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): WorkspaceResponse => WorkspaceResponse::from($result, $meta), $attributes['data']),
            $attributes['first_id'],
            $attributes['last_id'],
            $attributes['has_more'],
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
            'data' => array_map(static fn (WorkspaceResponse $response): array => $response->toArray(), $this->data),
            'first_id' => $this->firstId,
            'last_id' => $this->lastId,
            'has_more' => $this->hasMore,
        ]);
    }
}
