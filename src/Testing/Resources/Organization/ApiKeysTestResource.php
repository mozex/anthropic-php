<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ApiKeysContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\ApiKeys;
use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class ApiKeysTestResource implements ApiKeysContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return ApiKeys::class;
    }

    public function list(array $parameters = []): ApiKeyListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function retrieve(string $apiKeyId): ApiKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $apiKeyId, array $parameters): ApiKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
