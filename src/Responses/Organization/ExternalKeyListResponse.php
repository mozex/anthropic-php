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
 * A page of external keys, newest first: `nextPage` the cursor the next call takes as `page`, null on the last page.
 *
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>, next_page: ?string}>
 */
class ExternalKeyListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, ExternalKeyResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>, next_page: ?string}  $attributes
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
     * @param  array{data: array<int, array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): ExternalKeyResponse => ExternalKeyResponse::from($result, $meta), $attributes['data']),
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
            'data' => array_map(static fn (ExternalKeyResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
