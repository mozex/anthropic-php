<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\SessionResourcesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\SessionResources;
use Anthropic\Responses\Sessions\DeletedSessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResourceListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class SessionResourcesTestResource implements SessionResourcesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return SessionResources::class;
    }

    public function list(string $sessionId, array $parameters = []): SessionResourceListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every resource of a session, page by page: the client follows the cursor until the last page and yields one
     * `SessionResourceResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResourceResponse, mixed, void>
     */
    public function iterate(string $sessionId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): SessionResourceListResponse => $this->list($sessionId, $parameters), fn (SessionResourceListResponse $page): array => $page->data);
    }

    public function add(string $sessionId, array $parameters): SessionResourceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $sessionId, string $resourceId): SessionResourceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $sessionId, string $resourceId, array $parameters): SessionResourceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $sessionId, string $resourceId): DeletedSessionResourceResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
