<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Generator;

interface ApiKeysContract
{
    /**
     * Lists the organization's API keys.
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ApiKeyListResponse;

    /**
     * Lists every API key (Admin API keys only when `key_types` asks for them), page by page: the client follows the cursor
     * until the last page and yields one `ApiKeyResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ApiKeyResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Retrieves an API key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/retrieve
     */
    public function retrieve(string $apiKeyId): ApiKeyResponse;

    /**
     * Renames an API key or changes its status.
     *
     * @see https://platform.claude.com/docs/en/api/organization/api_keys/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $apiKeyId, array $parameters): ApiKeyResponse;
}
