<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Sessions\DeletedSessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResourceListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Generator;

interface SessionResourcesContract
{
    /**
     * Lists what a session has mounted, a page at a time (`page` takes the last page's `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $sessionId, array $parameters = []): SessionResourceListResponse;

    /**
     * Lists every resource of a session, page by page: the client follows the cursor until the last page and yields one
     * `SessionResourceResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SessionResourceResponse, mixed, void>
     */
    public function iterate(string $sessionId, array $parameters = []): Generator;

    /**
     * Mounts an uploaded file in a session: `['type' => 'file', 'file_id' => ..., 'mount_path' => '/data.csv']`, which
     * the agent reads below `/mnt/session/uploads`. Repositories and memory stores are attached when the session is
     * created.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/add
     *
     * @param  array<string, mixed>  $parameters
     */
    public function add(string $sessionId, array $parameters): SessionResourceResponse;

    /**
     * Retrieves something a session has mounted.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/retrieve
     */
    public function retrieve(string $sessionId, string $resourceId): SessionResourceResponse;

    /**
     * Replaces the token a mounted repository is reached with: `['authorization_token' => ...]`, which no answer shows.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $sessionId, string $resourceId, array $parameters): SessionResourceResponse;

    /**
     * Unmounts a resource from a session.
     *
     * @see https://platform.claude.com/docs/en/api/beta/sessions/resources/delete
     */
    public function delete(string $sessionId, string $resourceId): DeletedSessionResourceResponse;
}
