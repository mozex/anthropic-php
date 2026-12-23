<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ServiceAccountsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class ServiceAccounts implements ServiceAccountsContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's service accounts, newest first, a page at a time (`page` takes the last page's
     * `nextPage`): archived ones only with `include_archived`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ServiceAccountListResponse
    {
        $payload = Payload::list('organizations/service_accounts', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every service account, page by page: the client follows the cursor until the last page and yields one
     * `ServiceAccountResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ServiceAccountResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (ServiceAccountListResponse $page): array => $page->data);
    }

    /**
     * Creates a service account: `name` (lowercase letters, digits and hyphens, unique in the organization; a
     * duplicate is a 409), and optionally `description` and `organization_role` (`developer`, the default, or
     * `admin`, which a workload's token can't create: it takes a user's).
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): ServiceAccountResponse
    {
        $payload = Payload::create('organizations/service_accounts', $parameters);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a service account.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/retrieve
     */
    public function retrieve(string $serviceAccountId): ServiceAccountResponse
    {
        $payload = Payload::retrieve('organizations/service_accounts', $serviceAccountId);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a service account: `description` (`null` clears it, stored as an empty string) and `organization_role`
     * (`null` leaves it). The name can't change, an archived service account can't be updated, and setting the role
     * to `admin` takes a user's token.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $serviceAccountId, array $parameters): ServiceAccountResponse
    {
        $payload = Payload::modify('organizations/service_accounts', $serviceAccountId, $parameters);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives a service account, and its keys stop working. Archiving again answers with the first `archived_at`;
     * a service account a live federation rule still targets is a 400. A 403 `api_key_requester_unconfirmed` leaves it
     * archived with some of its keys still working: send it again.
     *
     * @see https://platform.claude.com/docs/en/api/organization/service_accounts/archive
     */
    public function archive(string $serviceAccountId): ServiceAccountResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/service_accounts', $serviceAccountId, 'archive'), []);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, archived_by_actor_id?: string|null, created_at: string, created_by_actor_id?: string|null, description?: string|null, name: string, organization_role: string, updated_at: string, updated_by_actor_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return ServiceAccountResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists, adds and removes a service account's workspaces, each call taking the service account's ID.
     */
    public function workspaces(): ServiceAccountWorkspaces
    {
        return new ServiceAccountWorkspaces($this->transporter);
    }
}
