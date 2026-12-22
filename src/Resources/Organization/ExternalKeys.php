<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ExternalKeysContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyListResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

/**
 * An external key's ID goes into the path encoded: on Claude Platform on AWS it's the KMS key's ARN, whose `:` and
 * `/` would otherwise change the path. An `ekey_...` ID encodes to itself.
 */
class ExternalKeys implements ExternalKeysContract
{
    use Paginates;
    use Transportable;

    /**
     * Registers a customer-managed encryption key: `provider_config` (`type` `aws` with `kms_arn`, `gcp` with
     * `key_name`, or `azure` with `vault_uri`, `key_name` and `tenant_id`), and optionally `display_name`, `geo`
     * (only `us`) and `user_profile_id`, which binds the key to one user profile for good.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): ExternalKeyResponse
    {
        $payload = Payload::create('organizations/external_keys', $parameters);

        /** @var Response<array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ExternalKeyResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists the organization's external keys, newest first, a page at a time (`page` takes the last page's
     * `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ExternalKeyListResponse
    {
        $payload = Payload::list('organizations/external_keys', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ExternalKeyListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every external key, page by page: the client follows the cursor until the last page and yields one
     * `ExternalKeyResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ExternalKeyResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (ExternalKeyListResponse $page): array => $page->data);
    }

    /**
     * Retrieves an external key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/retrieve
     */
    public function retrieve(string $externalKeyId): ExternalKeyResponse
    {
        $payload = Payload::retrieve('organizations/external_keys', $externalKeyId);

        /** @var Response<array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ExternalKeyResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates an external key: `display_name` always, `geo` and `provider_config` only while no workspace uses the
     * key, since the data it already encrypted needs the original key to decrypt.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $externalKeyId, array $parameters): ExternalKeyResponse
    {
        $payload = Payload::modify('organizations/external_keys', $externalKeyId, $parameters);

        /** @var Response<array{id: string, type: string, attachment: array{type: string}, created_at: string, display_name?: string|null, geo: string, provider_config: array{type: string, kms_arn?: string, region?: string|null, role_arn?: string|null, key_name?: string, tenant_id?: string, vault_uri?: string, client_id?: string|null}, updated_at: string, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ExternalKeyResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes an external key. A key a workspace still uses, archived workspaces included, is refused.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/delete
     */
    public function delete(string $externalKeyId): DeletedExternalKeyResponse
    {
        $payload = Payload::delete('organizations/external_keys', $externalKeyId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedExternalKeyResponse::from($response->data(), $response->meta());
    }

    /**
     * Validates an external key: Anthropic runs an encrypt and decrypt round trip against the KMS key and waits up to
     * 30 seconds for it. A failed or timed-out round trip still answers 200, with `status` `failure` and the reason in
     * `error`. Claude Platform on AWS has no such call: it validates a key when a workspace attaches it.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/validate
     */
    public function validate(string $externalKeyId): ExternalKeyValidationResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/external_keys', $externalKeyId, 'validate'), []);

        /** @var Response<array{type: string, error?: string|null, status: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ExternalKeyValidationResponse::from($response->data(), $response->meta());
    }
}
