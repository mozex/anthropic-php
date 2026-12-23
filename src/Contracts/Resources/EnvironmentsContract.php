<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Environments\DeletedEnvironmentResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Generator;

interface EnvironmentsContract
{
    /**
     * Lists the environments, a page at a time (`page` takes the last page's `nextPage`), archived ones only with
     * `include_archived`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): EnvironmentListResponse;

    /**
     * Lists every environment, page by page: the client follows the cursor until the last page and yields one
     * `EnvironmentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, EnvironmentResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Creates an environment, the sandbox sessions run in: `name`, and optionally `config` (`['type' => 'cloud']` with
     * its `networking`, `limited` to the hosts you allow or `unrestricted`, and its `packages` by package manager; or
     * `['type' => 'self_hosted']`), `description` and `metadata`. Many sessions can use one, each in a sandbox of its
     * own.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): EnvironmentResponse;

    /**
     * Retrieves an environment.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/retrieve
     */
    public function retrieve(string $environmentId): EnvironmentResponse;

    /**
     * Updates an environment: a field left out stays, inside `config` too, whose lists are replaced whole. Environments
     * have no versions.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $environmentId, array $parameters): EnvironmentResponse;

    /**
     * Archives an environment: no new session can use it, and those running go on.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/archive
     */
    public function archive(string $environmentId): EnvironmentResponse;

    /**
     * Deletes an environment.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/delete
     */
    public function delete(string $environmentId): DeletedEnvironmentResponse;
}
