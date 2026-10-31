<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileListResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileUrlResponse;
use Generator;

interface UserProfilesContract
{
    /**
     * Creates a user profile for an end customer.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters = []): UserProfileResponse;

    /**
     * Lists the organization's user profiles.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): UserProfileListResponse;

    /**
     * Lists every user profile, page by page: the client follows the cursor until the last page and yields one
     * `UserProfileResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, UserProfileResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Retrieves a user profile.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/retrieve
     */
    public function retrieve(string $userProfileId): UserProfileResponse;

    /**
     * Updates a user profile.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $userProfileId, array $parameters): UserProfileResponse;

    /**
     * Deletes a user profile.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/delete
     */
    public function delete(string $userProfileId): DeletedUserProfileResponse;

    /**
     * Creates a URL for the person a user profile represents to take an action, such as enrolling in a program.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/action_urls/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function createActionUrl(string $userProfileId, array $parameters): UserProfileUrlResponse;
}
