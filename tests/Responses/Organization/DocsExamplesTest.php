<?php

declare(strict_types=1);

use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\InviteListResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\Responses\Organization\OrganizationResponse;
use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;

test('docs examples round-trip through toArray()', function (string $class, string $example) {
    $attributes = json_decode(organizationDocsExamples()[$example], true);

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'organization' => [OrganizationResponse::class, 'organization'],
    'user' => [UserResponse::class, 'user'],
    'user list' => [UserListResponse::class, 'user list'],
    'deleted user' => [DeletedUserResponse::class, 'deleted user'],
    'invite' => [InviteResponse::class, 'invite'],
    'invite list' => [InviteListResponse::class, 'invite list'],
    'deleted invite' => [DeletedInviteResponse::class, 'deleted invite'],
    'API key' => [ApiKeyResponse::class, 'API key'],
    'API key list' => [ApiKeyListResponse::class, 'API key list'],
    'rate limit list' => [RateLimitListResponse::class, 'rate limit list'],
    'rate limit list (2023-06-01)' => [RateLimitListResponse::class, 'rate limit list (2023-06-01)'],
]);

test('composed API keys round-trip through toArray()', function (array $attributes) {
    expect(ApiKeyResponse::from($attributes, meta())->toArray())->toBe($attributes);
})->with(fn (): array => array_map(fn (array $attributes): array => [$attributes], apiKeyComposedShapes()));

test('a fake round-trips through from()', function () {
    $key = ApiKeyResponse::fake(['name' => 'New Key Name']);

    expect(ApiKeyResponse::from($key->toArray(), meta())->toArray())->toBe($key->toArray())
        ->and($key->name)->toBe('New Key Name')
        ->and(UserListResponse::fake()->data[0]->id)->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and(InviteResponse::fake()['rbac_group_ids'])->toBe(['string'])
        ->and(RateLimitListResponse::fake(['data' => [['group_type' => 'model_group']]])->data[0]['group_type'])->toBe('model_group')
        ->and(OrganizationResponse::fake()->id)->toBe('12345678-1234-5678-1234-567812345678');
});
