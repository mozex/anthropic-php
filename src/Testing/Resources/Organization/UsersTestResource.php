<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\UsersContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\Users;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class UsersTestResource implements UsersContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Users::class;
    }

    public function list(array $parameters = []): UserListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function retrieve(string $userId): UserResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $userId, array $parameters): UserResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function remove(string $userId): DeletedUserResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
