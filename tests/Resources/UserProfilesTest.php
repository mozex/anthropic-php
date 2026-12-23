<?php

declare(strict_types=1);

use Anthropic\Resources\UserProfiles;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;
use Anthropic\Responses\UserProfiles\EnforcementAction;
use Anthropic\Responses\UserProfiles\UserProfileListResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Responses\UserProfiles\UserProfileUrlResponse;
use Anthropic\Testing\ClientFake;

test('a profile is created with the guide\'s fields, an empty map going out as {}', function () {
    $history = [];
    $client = historyClient($history, userProfilesDocsExamples()['profile'], userProfilesDocsExamples()['profile']);

    // the guide's passthrough profile, with an empty metadata map
    $profile = $client->userProfiles()->create([
        'name' => 'Acme Analytics, Inc.',
        'access_type' => 'passthrough',
        'external_user_details' => ['reference_id' => 'cust-8f2a1c', 'country' => 'US'],
        'metadata' => [],
    ]);
    $client->userProfiles()->create();

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/user_profiles')
        ->and((string) sentRequest($history)->getBody())->toBe('{"name":"Acme Analytics, Inc.","access_type":"passthrough","external_user_details":{"reference_id":"cust-8f2a1c","country":"US"},"metadata":{}}')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{}')
        ->and($profile)->toBeInstanceOf(UserProfileResponse::class)
        ->id->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->type->toBe('user_profile')
        ->accessType->toBe('application')
        ->name->toBe('Example User')
        ->metadata->toBe([])
        ->enforcementStatus->toBe('unrestricted')
        ->createdAt->toBe('2026-03-15T10:00:00Z')
        ->updatedAt->toBe('2026-03-15T10:00:00Z')
        ->and($profile->externalUserDetails)
        ->accountStatus->toBe('active')
        ->country->toBe('US')
        ->emailHash->toBeNull()
        ->entityType->toBe('business')
        ->nameHash->toBeNull()
        ->onboardedAt->toBe('2024-11-02T08:15:00Z')
        ->referenceId->toBe('user_12345')
        ->and($profile->enforcementActions[0] ?? null)->toBeInstanceOf(EnforcementAction::class)
        ->type->toBe('restriction')
        ->id->toBe('enac_011CZkZCu8hGbp5mYRQgUmz9')
        ->action->toBe('verify')
        ->expiresAt->toBeNull()
        ->openedAt->toBe('2026-10-02T19:30:00Z')
        ->reason->toBe('fraud_or_abuse')
        ->and($profile->programs['cyber']['status'] ?? null)->toBe('active');
});

test('profiles are listed by enforcement status, walked past an empty page that has a next one, retrieved, updated and deleted', function () {
    $history = [];
    // composed: a filtered page the service cut short, then the docs' page as the last
    $empty = '{"data":[],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}';
    $last = json_encode([...json_decode(userProfilesDocsExamples()['profile list'], true), 'next_page' => null]);
    $client = historyClient($history, $empty, $last, userProfilesDocsExamples()['profile'], userProfilesDocsExamples()['profile'], userProfilesDocsExamples()['deleted profile'], userProfilesDocsExamples()['profile']);

    $walked = iterator_to_array($client->userProfiles()->iterate(['enforcement_status' => ['restricted', 'banned']]), false);
    $profile = $client->userProfiles()->retrieve('uprof_011CZkZCu8hGbp5mYRQgUmz9');
    // the guide's update, with a metadata key removed
    $client->userProfiles()->update('uprof_011CZkZCu8hGbp5mYRQgUmz9', ['external_user_details' => ['account_status' => 'suspended'], 'metadata' => ['plan' => '']]);
    $deleted = $client->userProfiles()->delete('uprof_011CZkZCu8hGbp5mYRQgUmz9');
    $client->userProfiles()->update('uprof_011CZkZCu8hGbp5mYRQgUmz9', ['external_user_details' => []]);

    expect($walked)->toHaveCount(1)
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('enforcement_status%5B%5D=restricted&enforcement_status%5B%5D=banned')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('enforcement_status%5B%5D=restricted&enforcement_status%5B%5D=banned&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo%3D')
        ->and($profile->id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and(sentRequest($history, 3)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and((string) sentRequest($history, 3)->getBody())->toBe('{"external_user_details":{"account_status":"suspended"},"metadata":{"plan":""}}')
        ->and((string) sentRequest($history, 5)->getBody())->toBe('{"external_user_details":{}}')
        ->and($deleted)->toBeInstanceOf(DeletedUserProfileResponse::class)
        ->type->toBe('user_profile_deleted')
        ->and(sentRequest($history, 4)->getMethod())->toBe('DELETE');
});

test('an action URL takes its action, and the beta\'s enrollment URL goes out with its header and an empty object', function () {
    $history = [];
    $client = historyClient($history, userProfilesDocsExamples()['action URL'], userProfilesDocsExamples()['enrollment URL']);

    $action = $client->userProfiles()->createActionUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9', ['action' => ['type' => 'enroll_end_user']]);
    $enrollment = $client->userProfiles()->createEnrollmentUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9');

    expect(sentRequest($history)->getUri()->getPath())->toBe('/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9/action_urls')
        ->and((string) sentRequest($history)->getBody())->toBe('{"action":{"type":"enroll_end_user"}}')
        ->and(sentRequest($history)->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($action)->toBeInstanceOf(UserProfileUrlResponse::class)
        ->type->toBe('user_profile_action_url')
        ->url->toBe('https://platform.claude.com/user-profiles/enrollment/M3J0bGJxZ2ppMnptbnB1')
        ->expiresAt->toBe('2026-03-15T10:15:00Z')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9/enrollment_url')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-beta'))->toBe('user-profiles-2026-08-18')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{}')
        ->and($enrollment->type)->toBe('enrollment_url');
});

test('a profile in a legacy beta\'s shape builds with nulls and gains no key', function () {
    $profile = UserProfileResponse::from(userProfileLegacyShape(), MetaInformation::from([]));

    expect($profile)
        ->accessType->toBeNull()
        ->externalUserDetails->toBeNull()
        ->enforcementStatus->toBeNull()
        ->enforcementActions->toBeNull()
        ->programs->toBeNull()
        ->and($profile->toArray())->toBe(userProfileLegacyShape());
});

test('the fake records user profiles and answers with the docs\' shapes', function () {
    $fake = new ClientFake;

    $profile = $fake->userProfiles()->create(['name' => 'Acme Analytics, Inc.']);
    $page = $fake->userProfiles()->list();
    $url = $fake->userProfiles()->createActionUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9', ['action' => ['type' => 'enroll_end_user']]);

    expect($profile->id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and($page)->toBeInstanceOf(UserProfileListResponse::class)
        ->nextPage->toBeNull()
        ->and($url->type)->toBe('user_profile_action_url')
        ->and(DeletedUserProfileResponse::fake()->id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9');

    $fake->assertSent(UserProfiles::class, fn (string $method, mixed $parameters = null): bool => $method === 'create' && is_array($parameters) && ($parameters['name'] ?? null) === 'Acme Analytics, Inc.');
    $fake->assertSent(UserProfiles::class, 3);
});
