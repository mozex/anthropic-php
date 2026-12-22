<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspacesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\WorkspaceListResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use ArrayObject;
use Generator;

class Workspaces implements WorkspacesContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's workspaces, a page at a time (`after_id` takes the last page's `lastId`): archived
     * ones only with `include_archived`, and the Default Workspace only with `include_default`.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): WorkspaceListResponse
    {
        $payload = Payload::list('organizations/workspaces', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}>, first_id: ?string, last_id: ?string, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every workspace, page by page: the client follows the cursor until the last page and yields one
     * `WorkspaceResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (WorkspaceListResponse $page): array => $page->data);
    }

    /**
     * Creates a workspace: `name`, and optionally `display_color` (a hex color such as `#6C5BB9`), `tags` (string
     * pairs, no key starting with `anthropic`), `data_residency` (`workspace_geo`, fixed once created;
     * `allowed_inference_geos`, a list such as `['us']` or `unrestricted`, the default; `default_inference_geo`, one of
     * those allowed), `external_key_id` (a customer-managed encryption key) and `user_profile_id` (a user profile every
     * request through the workspace must then name). The key and the user profile can't be changed once attached.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): WorkspaceResponse
    {
        $payload = Payload::create('organizations/workspaces', self::withObjects($parameters));

        /** @var Response<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves a workspace, the Default Workspace included.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/retrieve
     */
    public function retrieve(string $workspaceId): WorkspaceResponse
    {
        $payload = Payload::retrieve('organizations/workspaces', $workspaceId);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a workspace: `name`, `display_color`, `tags`, `data_residency` (its `allowed_inference_geos` and
     * `default_inference_geo`; `workspace_geo` never changes), and `external_key_id` or `user_profile_id` while the
     * workspace has none. The Default Workspace can't be renamed or given a user profile.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $workspaceId, array $parameters): WorkspaceResponse
    {
        $payload = Payload::modify('organizations/workspaces', $workspaceId, self::withObjects($parameters));

        /** @var Response<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives a workspace, which can't be undone: every API key created for it is archived with it, and keys that
     * aren't scoped to a workspace can no longer act in it. The Default Workspace can't be archived.
     *
     * @see https://platform.claude.com/docs/en/api/organization/workspaces/archive
     */
    public function archive(string $workspaceId): WorkspaceResponse
    {
        $payload = Payload::create(ResourceUri::path('organizations/workspaces', $workspaceId, 'archive'), []);

        /** @var Response<array{id: string, type: string, archived_at?: string|null, compartment_id?: string|null, created_at: string, data_residency?: array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}, display_color?: string|null, external_key_id?: string|null, name: string, tags?: array<string, string>, user_profile_id?: string|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return WorkspaceResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists, adds, retrieves, updates and removes a workspace's members, each call taking the workspace's ID.
     */
    public function members(): WorkspaceMembers
    {
        return new WorkspaceMembers($this->transporter);
    }

    /**
     * Lists, adds, retrieves, updates and removes a workspace's service accounts, each call taking the workspace's
     * ID. These calls take an `org:admin` OAuth token, never an Admin API key.
     */
    public function serviceAccounts(): WorkspaceServiceAccounts
    {
        return new WorkspaceServiceAccounts($this->transporter);
    }

    /**
     * Lists a workspace's rate limits and sets its overrides, each call taking the workspace's ID.
     */
    public function rateLimits(): WorkspaceRateLimits
    {
        return new WorkspaceRateLimits($this->transporter);
    }

    /**
     * The parameters with an empty `tags` or `data_residency` as an object: a literal `[]` would encode as a list,
     * which the API refuses for a map (clearing a workspace's tags sends `{}`).
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withObjects(array $parameters): array
    {
        foreach (['tags', 'data_residency'] as $key) {
            if (($parameters[$key] ?? null) === []) {
                $parameters[$key] = new ArrayObject;
            }
        }

        return $parameters;
    }
}
