<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\UserProfilesContract;
use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileListResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileUrlResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use ArrayObject;
use Generator;

class UserProfiles implements UserProfilesContract
{
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * The beta the enrollment URL endpoint is documented under.
     */
    private const ENROLLMENT_BETA = 'user-profiles-2026-08-18';

    /**
     * Creates a user profile for an end customer, once, at onboarding: every call makes a new one. Send its `id` as
     * the `user_profile_id` option (`$client->withOptions(['user_profile_id' => $id])`) on the requests made for them.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters = []): UserProfileResponse
    {
        $payload = Payload::create('user_profiles', self::withObjects($parameters));

        /** @var Response<array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists the organization's user profiles, a page at a time (`page` takes the last page's `nextPage`). With
     * `enforcement_status` set, a page can be short or empty and still have a next one.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): UserProfileListResponse
    {
        $payload = Payload::list('user_profiles', $parameters);

        /** @var Response<array{data: array<int, array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileListResponse::from($response->data(), $response->meta());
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

    /**
     * Retrieves a user profile: the only answer with its programs in full.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/retrieve
     */
    public function retrieve(string $userProfileId): UserProfileResponse
    {
        $payload = Payload::retrieve('user_profiles', $userProfileId);

        /** @var Response<array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates a user profile: each field sent replaces the stored one, `metadata` merges (an empty string removes a
     * key), and a value set in `external_user_details` can't be cleared.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $userProfileId, array $parameters): UserProfileResponse
    {
        $payload = Payload::modify('user_profiles', $userProfileId, self::withObjects($parameters));

        /** @var Response<array{type: string, id: string, access_type?: string, created_at: string, updated_at: string, enforcement_actions?: array<int, array{type: string, id: string, action: ?string, expires_at: ?string, opened_at: string, reason: string}>, enforcement_status?: string, external_user_details?: array{account_status: ?string, country: ?string, email_hash: ?string, entity_type: ?string, name_hash: ?string, onboarded_at: ?string, reference_id: ?string}, metadata: array<string, string>, name: ?string, programs?: array<string, mixed>}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes a user profile.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/delete
     */
    public function delete(string $userProfileId): DeletedUserProfileResponse
    {
        $payload = Payload::delete('user_profiles', $userProfileId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedUserProfileResponse::from($response->data(), $response->meta());
    }

    /**
     * Creates a URL for the person a user profile represents to take an action: `action` `['type' =>
     * 'enroll_end_user']` to enroll in a program. Anyone holding the URL can open it until `expiresAt`.
     *
     * @see https://platform.claude.com/docs/en/api/user_profiles/action_urls/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function createActionUrl(string $userProfileId, array $parameters): UserProfileUrlResponse
    {
        $payload = Payload::create(ResourceUri::path('user_profiles', $userProfileId, 'action_urls'), $parameters);

        /** @var Response<array{type: string, url: string, expires_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileUrlResponse::from($response->data(), $response->meta());
    }

    /**
     * Creates an enrollment URL, the beta's way to what `createActionUrl()` does with `enroll_end_user`; it goes out
     * with the `user-profiles-2026-08-18` beta.
     *
     * @see https://platform.claude.com/docs/en/api/beta/user_profiles/create_enrollment_url
     */
    public function createEnrollmentUrl(string $userProfileId): UserProfileUrlResponse
    {
        $payload = Payload::create(ResourceUri::path('user_profiles', $userProfileId, 'enrollment_url'), [])->withBetas([self::ENROLLMENT_BETA]);

        /** @var Response<array{type: string, url: string, expires_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return UserProfileUrlResponse::from($response->data(), $response->meta());
    }

    /**
     * The parameters with an empty `metadata` or `external_user_details` as an empty object: decoded JSON and a
     * literal `[]` both encode as a list, which the API refuses for a map.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withObjects(array $parameters): array
    {
        foreach (['metadata', 'external_user_details'] as $key) {
            if (($parameters[$key] ?? null) === []) {
                $parameters[$key] = new ArrayObject;
            }
        }

        return $parameters;
    }
}
