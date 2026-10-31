<?php

declare(strict_types=1);

use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileListResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileUrlResponse;

// compared as decoded arrays: a profile's `metadata: {}` and a list's `tiers: {}` come back as `[]`, as every
// response decoded into arrays does; the update path sends an empty map as `{}` again
test('docs examples round-trip through toArray()', function (string $class, string $example) {
    $attributes = json_decode(userProfilesDocsExamples()[$example], true);

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'profile' => [UserProfileResponse::class, 'profile'],
    'profile list' => [UserProfileListResponse::class, 'profile list'],
    'deleted profile' => [DeletedUserProfileResponse::class, 'deleted profile'],
    'action URL' => [UserProfileUrlResponse::class, 'action URL'],
    'enrollment URL' => [UserProfileUrlResponse::class, 'enrollment URL'],
]);

test('a fake round-trips through from()', function () {
    $profile = UserProfileResponse::fake(['name' => 'Acme Analytics, Inc.']);

    expect(UserProfileResponse::from($profile->toArray(), meta())->toArray())->toBe($profile->toArray())
        ->and($profile->name)->toBe('Acme Analytics, Inc.')
        ->and(UserProfileListResponse::fake()->data[0]->id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and(UserProfileUrlResponse::fake()['url'])->toBe('https://platform.claude.com/user-profiles/enrollment/M3J0bGJxZ2ppMnptbnB1');
});
