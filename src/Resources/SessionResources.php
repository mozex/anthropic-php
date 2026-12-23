<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\SessionResourcesContract;
use Anthropic\Responses\Sessions\DeletedSessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResourceListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;
use SensitiveParameter;

/**
 * @phpstan-import-type SessionResourceShape from SessionResourceResponse
 * @phpstan-import-type SessionResourceListShape from SessionResourceListResponse
 */
class SessionResources implements SessionResourcesContract
{
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists what a session has mounted, a page at a time (`page` takes the last page's `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $sessionId, array $parameters = []): SessionResourceListResponse
    {
        $payload = Payload::list(ResourceUri::path('sessions', $sessionId, 'resources'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionResourceListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResourceListResponse::from($response->data(), $response->meta());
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

    /**
     * Mounts an uploaded file in a session: `['type' => 'file', 'file_id' => ..., 'mount_path' => '/data.csv']`, which
     * the agent reads below `/mnt/session/uploads`. Repositories and memory stores are attached when the session is
     * created.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $sessionId, array $parameters): SessionResourceResponse
    {
        $payload = Payload::create(ResourceUri::path('sessions', $sessionId, 'resources'), $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionResourceShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResourceResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves something a session has mounted.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/retrieve
     */
    public function retrieve(string $sessionId, string $resourceId): SessionResourceResponse
    {
        $payload = Payload::retrieve(ResourceUri::path('sessions', $sessionId, 'resources'), $resourceId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionResourceShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResourceResponse::from($response->data(), $response->meta());
    }

    /**
     * Replaces the token a mounted repository is reached with: `['authorization_token' => ...]`, which no answer shows.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $sessionId, string $resourceId, #[SensitiveParameter] array $parameters): SessionResourceResponse
    {
        $payload = Payload::modify(ResourceUri::path('sessions', $sessionId, 'resources'), $resourceId, $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<SessionResourceShape> $response */
        $response = $this->transporter->requestObject($payload);

        return SessionResourceResponse::from($response->data(), $response->meta());
    }

    /**
     * Unmounts a resource from a session.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/delete
     */
    public function delete(string $sessionId, string $resourceId): DeletedSessionResourceResponse
    {
        $payload = Payload::delete(ResourceUri::path('sessions', $sessionId, 'resources'), $resourceId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<array{id: string, type: string, session_resource_id?: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedSessionResourceResponse::from($response->data(), $response->meta());
    }
}
