<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\UsersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class Users implements UsersContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's members, a page at a time (`after_id` takes the last page's `lastId`), filtered by
     * `email` or by `roles`, a list of roles.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): UserListResponse
    {
        $payload = Payload::list('organizations/users', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, added_at: string, email: string, name: string, role: string}>, first_id: ?string, last_id: ?string, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every member, page by page: the client follows the cursor until the last page and yields one
     * `UserResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, UserResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (UserListResponse $page): array => $page->data);
    }

    /**
     * Retrieves a member of the organization.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/retrieve
     */
    public function retrieve(string $userId): UserResponse
    {
        $payload = Payload::retrieve('organizations/users', $userId);

        /** @var Response<array{id: string, type: string, added_at: string, email: string, name: string, role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a member's organization role: `role` `user`, `developer`, `billing` or `claude_code_user` in a Console
     * organization (`admin` can't be given through the API), `user` or `managed` in a Claude Enterprise one.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $userId, array $parameters): UserResponse
    {
        $payload = Payload::modify('organizations/users', $userId, $parameters);

        /** @var Response<array{id: string, type: string, added_at: string, email: string, name: string, role: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserResponse::from($response->data(), $response->meta());
    }

    /**
     * Removes a member from the organization.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/remove
     */
    public function remove(string $userId): DeletedUserResponse
    {
        $payload = Payload::delete('organizations/users', $userId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedUserResponse::from($response->data(), $response->meta());
    }
}
