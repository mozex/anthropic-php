<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;
use Generator;

interface UsersContract
{
    /**
     * Lists the organization's members.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): UserListResponse;

    /**
     * Lists every member, page by page: the client follows the cursor until the last page and yields one
     * `UserResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, UserResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Retrieves a member of the organization.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/retrieve
     */
    public function retrieve(string $userId): UserResponse;

    /**
     * Updates a member's organization role.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $userId, array $parameters): UserResponse;

    /**
     * Removes a member from the organization.
     *
     * @see https://platform.claude.com/docs/en/api/organization/users/remove
     */
    public function remove(string $userId): DeletedUserResponse;
}
