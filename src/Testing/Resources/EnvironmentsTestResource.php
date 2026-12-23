<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\EnvironmentsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Environments;
use Anthropic\Responses\Environments\DeletedEnvironmentResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class EnvironmentsTestResource implements EnvironmentsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Environments::class;
    }

    public function list(array $parameters = []): EnvironmentListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every environment, page by page: the client follows the cursor until the last page and yields one
     * `EnvironmentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, EnvironmentResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (EnvironmentListResponse $page): array => $page->data);
    }

    public function create(array $parameters): EnvironmentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $environmentId): EnvironmentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $environmentId, array $parameters): EnvironmentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $environmentId): EnvironmentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $environmentId): DeletedEnvironmentResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
