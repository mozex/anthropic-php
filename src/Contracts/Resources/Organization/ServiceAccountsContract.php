<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Generator;

interface ServiceAccountsContract
{
    /**
     * Lists the organization's service accounts.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ServiceAccountListResponse;

    /**
     * Lists every service account, page by page: the client follows the cursor until the last page and yields one
     * `ServiceAccountResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Creates a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): ServiceAccountResponse;

    /**
     * Retrieves a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/retrieve
     */
    public function retrieve(string $serviceAccountId): ServiceAccountResponse;

    /**
     * Updates a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $serviceAccountId, array $parameters): ServiceAccountResponse;

    /**
     * Archives a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/archive
     */
    public function archive(string $serviceAccountId): ServiceAccountResponse;

    /**
     * Lists, adds and removes a service account's workspaces.
     */
    public function workspaces(): ServiceAccountWorkspacesContract;
}
