<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ApiKeysContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class ApiKeys implements ApiKeysContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's API keys, a page at a time (`after_id` takes the last page's `lastId`), filtered by
     * `status` (`active`, `inactive`, `archived`, `expired`), `workspace_id`, `created_by_user_id`, `principal_ids` or
     * `key_types`. A `workspace_id` filter never returns a key scoped to the organization, and the list leaves Admin API
     * keys out unless `key_types` asks for `legacy_admin`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ApiKeyListResponse
    {
        $payload = Payload::list('organizations/api_keys', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return ApiKeyListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every API key (Admin API keys only when `key_types` asks for them), page by page: the client follows the cursor
     * until the last page and yields one `ApiKeyResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ApiKeyResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (ApiKeyListResponse $page): array => $page->data);
    }

    /**
     * Retrieves an API key: its name, status, scope and the hint of its secret, never the secret itself.
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/retrieve
     */
    public function retrieve(string $apiKeyId): ApiKeyResponse
    {
        $payload = Payload::retrieve('organizations/api_keys', $apiKeyId);

        /** @var Response<array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ApiKeyResponse::from($response->data(), $response->meta());
    }

    /**
     * Renames an API key (`name`) or changes its `status` (`active`, `inactive` or `archived`).
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $apiKeyId, array $parameters): ApiKeyResponse
    {
        $payload = Payload::modify('organizations/api_keys', $apiKeyId, $parameters);

        /** @var Response<array{id: string, type: string, created_at: string, created_by?: array{id: string, type: string}|null, expires_at?: string|null, key_type?: string, name: string, partial_key_hint?: string|null, principal?: array{type: string, user_id?: string, service_account_id?: string}|null, scope?: array{type: string, workspace_id?: string}, status: string, workspace_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ApiKeyResponse::from($response->data(), $response->meta());
    }
}
