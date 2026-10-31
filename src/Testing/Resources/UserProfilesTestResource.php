<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\UserProfilesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\UserProfiles;
use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileListResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileUrlResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class UserProfilesTestResource implements UserProfilesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return UserProfiles::class;
    }

    public function create(array $parameters = []): UserProfileResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function list(array $parameters = []): UserProfileListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every user profile, page by page: the client follows the cursor until the last page and yields one
     * `UserProfileResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, UserProfileResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (UserProfileListResponse $page): array => $page->data);
    }

    public function retrieve(string $userProfileId): UserProfileResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(string $userProfileId, array $parameters): UserProfileResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $userProfileId): DeletedUserProfileResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function createActionUrl(string $userProfileId, array $parameters): UserProfileUrlResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function createEnrollmentUrl(string $userProfileId): UserProfileUrlResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
