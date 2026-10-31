<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ExternalKeysContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\ExternalKeys;
use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyListResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class ExternalKeysTestResource implements ExternalKeysContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return ExternalKeys::class;
    }

    public function create(array $parameters): ExternalKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function list(array $parameters = []): ExternalKeyListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function retrieve(string $externalKeyId): ExternalKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $externalKeyId, array $parameters): ExternalKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $externalKeyId): DeletedExternalKeyResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function validate(string $externalKeyId): ExternalKeyValidationResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
