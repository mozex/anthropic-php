<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\SessionsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Sessions;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class SessionsTestResource implements SessionsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Sessions::class;
    }

    public function list(array $parameters = []): SessionListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every session, page by page: the client follows the cursor until the last page and yields one
     * `SessionResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (SessionListResponse $page): array => $page->data);
    }

    public function create(array $parameters): SessionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $sessionId): SessionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $sessionId, array $parameters): SessionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function archive(string $sessionId): SessionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $sessionId): DeletedSessionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function resources(): SessionResourcesTestResource
    {
        return new SessionResourcesTestResource($this->fake);
    }

    public function events(): SessionEventsTestResource
    {
        return new SessionEventsTestResource($this->fake);
    }
}
