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
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}>
 */
class ApiKeyListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, ApiKeyResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}  $attributes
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
     * @param  array{data: array<int, array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): ApiKeyResponse => ApiKeyResponse::from($result, $meta), $attributes['data']),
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
            'data' => array_map(static fn (ApiKeyResponse $response): array => $response->toArray(), $this->data),
            'first_id' => $this->firstId,
            'last_id' => $this->lastId,
            'has_more' => $this->hasMore,
        ]);
    }
}
