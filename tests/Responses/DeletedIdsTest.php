<?php

declare(strict_types=1);

use Anthropic\Responses\Batches\DeletedBatchResponse;
use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\UserProfiles\DeletedUserProfileResponse;

// every deletion whose `id` the reference deprecates for a name of its own
dataset('deletions', [
    'batch' => [DeletedBatchResponse::class, 'message_batch_id', 'messageBatchId'],
    'skill' => [DeletedSkillResponse::class, 'skill_id', 'skillId'],
    'skill version' => [DeletedSkillVersionResponse::class, 'skill_version_id', 'skillVersionId'],
    'user profile' => [DeletedUserProfileResponse::class, 'user_profile_id', 'userProfileId'],
    'user' => [DeletedUserResponse::class, 'user_id', 'userId'],
    'invite' => [DeletedInviteResponse::class, 'invite_id', 'inviteId'],
    'external key' => [DeletedExternalKeyResponse::class, 'external_key_id', 'externalKeyId'],
]);

test('a deletion reads both of its IDs', function (string $class, string $key, string $property) {
    $response = $class::from(['id' => 'old', $key => 'named', 'type' => 'deleted'], meta());

    expect($response->id)->toBe('old')
        ->and($response->{$property})->toBe('named')
        ->and($response[$key])->toBe('named')
        ->and($response->toArray())->toBe(['id' => 'old', $key => 'named', 'type' => 'deleted']);
})->with('deletions');

test('a deletion with one ID gives it under both names, and adds no named key', function (string $class, string $key, string $property) {
    $before = $class::from(['id' => 'thing_1', 'type' => 'deleted'], meta());
    $after = $class::from([$key => 'thing_2', 'type' => 'deleted'], meta());

    expect($before->id)->toBe('thing_1')
        ->and($before->{$property})->toBe('thing_1')
        ->and($before->toArray())->toBe(['id' => 'thing_1', 'type' => 'deleted'])
        ->and($after->id)->toBe('thing_2')
        ->and($after->{$property})->toBe('thing_2')
        ->and($after['id'])->toBe('thing_2');
})->with('deletions');

test('a fake whose ID is overridden gives it under both names', function (string $class, string $key, string $property) {
    $fake = $class::fake(['id' => 'thing_3']);

    expect($fake->id)->toBe('thing_3')->and($fake->{$property})->toBe('thing_3');
})->with('deletions');
