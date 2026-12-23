<?php

declare(strict_types=1);

use Anthropic\Resources\Organization;
use Anthropic\Resources\Organization\ApiKeys;
use Anthropic\Resources\Organization\Invites;
use Anthropic\Resources\Organization\RateLimits;
use Anthropic\Resources\Organization\Users;
use Anthropic\Responses\Organization\ApiKeyCreatedBy;
use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyPrincipal;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Responses\Organization\ApiKeyScope;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\Responses\Organization\OrganizationResponse;
use Anthropic\Responses\Organization\RateLimitGroup;
use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\RateLimitResponse;
use Anthropic\Responses\Organization\RateLimitValue;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;
use Anthropic\Testing\ClientFake;

test('the organization is retrieved from organizations/me', function () {
    $history = [];
    $client = historyClient($history, organizationDocsExamples()['organization']);

    $organization = $client->organization()->retrieve();

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/me')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and($organization)->toBeInstanceOf(OrganizationResponse::class)
        ->id->toBe('12345678-1234-5678-1234-567812345678')
        ->type->toBe('organization')
        ->name->toBe('Organization Name')
        ->and($organization->meta()->requestId)->toBeNull();
});

test('a walk sends a filter that reads only once with every page', function () {
    $history = [];
    $client = historyClient($history, organizationDocsExamples()['user list'], organizationLastPage('user list'));
    $roles = (fn (): Generator => yield from ['user', 'developer'])();

    iterator_to_array($client->organization()->users()->iterate(['roles' => $roles]), false);

    expect(sentRequest($history)->getUri()->getQuery())->toBe('roles%5B%5D=user&roles%5B%5D=developer')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('roles%5B%5D=user&roles%5B%5D=developer&after_id=last_id');
});

test('members are found by email, walked by role page by page, retrieved, updated and removed', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['user list'],
        organizationDocsExamples()['user list'],
        organizationLastPage('user list'),
        organizationDocsExamples()['user'],
        organizationDocsExamples()['user'],
        organizationDocsExamples()['deleted user'],
    );

    $page = $client->organization()->users()->list(['email' => 'user@emaildomain.com']);
    $walked = iterator_to_array($client->organization()->users()->iterate(['limit' => 10, 'roles' => ['user', 'developer']]), false);
    $user = $client->organization()->users()->retrieve('user_01WxYzAbCdEfGhJkMnPqRsTu');
    // the reference's update
    $updated = $client->organization()->users()->update('user_01WxYzAbCdEfGhJkMnPqRsTu', ['role' => 'user']);
    $removed = $client->organization()->users()->remove('user_01WxYzAbCdEfGhJkMnPqRsTu');

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/users')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('email=user%40emaildomain.com')
        ->and($page)->toBeInstanceOf(UserListResponse::class)
        ->firstId->toBe('first_id')
        ->lastId->toBe('last_id')
        ->hasMore->toBeTrue()
        ->and($page->data[0])->toBeInstanceOf(UserResponse::class)
        ->id->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->type->toBe('user')
        ->email->toBe('user@emaildomain.com')
        ->name->toBe('Jane Doe')
        ->role->toBe('admin')
        ->addedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(UserResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=10&roles%5B%5D=user&roles%5B%5D=developer')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=10&roles%5B%5D=user&roles%5B%5D=developer&after_id=last_id')
        ->and(sentRequest($history, 3)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/users/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and($user->id)->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and(sentRequest($history, 4)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/users/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and((string) sentRequest($history, 4)->getBody())->toBe('{"role":"user"}')
        ->and($updated)->toBeInstanceOf(UserResponse::class)
        ->and(sentRequest($history, 5)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/users/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and($removed)->toBeInstanceOf(DeletedUserResponse::class)
        ->id->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->type->toBe('user_deleted');
});

test('invites are created, walked by status and role page by page, retrieved and deleted', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['invite'],
        organizationDocsExamples()['invite list'],
        organizationLastPage('invite list'),
        organizationDocsExamples()['invite'],
        organizationDocsExamples()['deleted invite'],
    );

    // the reference's invite
    $invite = $client->organization()->invites()->create(['email' => 'user@emaildomain.com', 'role' => 'user']);
    $walked = iterator_to_array($client->organization()->invites()->iterate(['statuses' => ['pending', 'expired'], 'roles' => ['user']]), false);
    $retrieved = $client->organization()->invites()->retrieve('invite_015gWxCN9Hfg2QhZwTK7Mdeu');
    $deleted = $client->organization()->invites()->delete('invite_015gWxCN9Hfg2QhZwTK7Mdeu');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/invites')
        ->and((string) sentRequest($history)->getBody())->toBe('{"email":"user@emaildomain.com","role":"user"}')
        ->and($invite)->toBeInstanceOf(InviteResponse::class)
        ->id->toBe('invite_015gWxCN9Hfg2QhZwTK7Mdeu')
        ->type->toBe('invite')
        ->email->toBe('user@emaildomain.com')
        ->role->toBe('admin')
        ->status->toBe('pending')
        ->rbacGroupIds->toBe(['string'])
        ->invitedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->expiresAt->toBe('2024-11-20T23:58:27.427722Z')
        ->acceptedAt->toBe('2019-12-27T18:11:19.117Z')
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(InviteResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/invites')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('statuses%5B%5D=pending&statuses%5B%5D=expired&roles%5B%5D=user')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('statuses%5B%5D=pending&statuses%5B%5D=expired&roles%5B%5D=user&after_id=last_id')
        ->and(sentRequest($history, 3)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/invites/invite_015gWxCN9Hfg2QhZwTK7Mdeu')
        ->and($retrieved->id)->toBe('invite_015gWxCN9Hfg2QhZwTK7Mdeu')
        ->and(sentRequest($history, 4)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/invites/invite_015gWxCN9Hfg2QhZwTK7Mdeu')
        ->and($deleted)->toBeInstanceOf(DeletedInviteResponse::class)
        ->id->toBe('invite_015gWxCN9Hfg2QhZwTK7Mdeu')
        ->type->toBe('invite_deleted');
});

test('an invite with no RBAC groups and not accepted reads [] and null, and gains no key', function () {
    // composed: the reference's invite, pending and outside Claude Enterprise
    $sent = [...json_decode(organizationDocsExamples()['invite'], true), 'accepted_at' => null, 'rbac_group_ids' => []];
    $older = array_diff_key($sent, ['accepted_at' => true, 'rbac_group_ids' => true]);

    expect(InviteResponse::from($sent, meta()))
        ->acceptedAt->toBeNull()
        ->rbacGroupIds->toBe([])
        ->toArray()->toBe($sent)
        ->and(InviteResponse::from($older, meta()))
        ->acceptedAt->toBeNull()
        ->rbacGroupIds->toBe([])
        ->toArray()->toBe($older);
});

test('API keys are listed by status and workspace, walked page by page, retrieved, renamed and deactivated', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['API key list'],
        organizationDocsExamples()['API key list'],
        organizationLastPage('API key list'),
        organizationDocsExamples()['API key'],
        organizationDocsExamples()['API key'],
        organizationDocsExamples()['API key'],
    );

    // the guide's list
    $page = $client->organization()->apiKeys()->list(['limit' => 10, 'status' => 'active', 'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']);
    $walked = iterator_to_array($client->organization()->apiKeys()->iterate(['created_by_user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu']), false);
    $key = $client->organization()->apiKeys()->retrieve('apikey_01Rj2N8SVvo6BePZj99NhmiT');
    // the guide's update, then the reference's
    $client->organization()->apiKeys()->update('apikey_01Rj2N8SVvo6BePZj99NhmiT', ['status' => 'inactive', 'name' => 'New Key Name']);
    $client->organization()->apiKeys()->update('apikey_01Rj2N8SVvo6BePZj99NhmiT', []);

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/api_keys')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('limit=10&status=active&workspace_id=wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($page)->toBeInstanceOf(ApiKeyListResponse::class)
        ->firstId->toBe('first_id')
        ->lastId->toBe('last_id')
        ->hasMore->toBeTrue()
        ->and($page->data[0])->toBeInstanceOf(ApiKeyResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(ApiKeyResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('created_by_user_id=user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('created_by_user_id=user_01WxYzAbCdEfGhJkMnPqRsTu&after_id=last_id')
        ->and(sentRequest($history, 3)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/api_keys/apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->and($key)
        ->id->toBe('apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->type->toBe('api_key')
        ->name->toBe('Developer Key')
        ->status->toBe('active')
        ->partialKeyHint->toBe('sk-ant-api03-R2D...igAA')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->expiresAt->toBe('2024-10-30T23:58:27.427722Z')
        ->keyType->toBe('user')
        ->and($key->createdBy)->toBeInstanceOf(ApiKeyCreatedBy::class)
        ->id->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->type->toBe('user')
        ->and($key->principal)->toBeInstanceOf(ApiKeyPrincipal::class)
        ->type->toBe('user_actor')
        ->userId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->serviceAccountId->toBeNull()
        ->and($key->scope)->toBeInstanceOf(ApiKeyScope::class)
        ->type->toBe('workspace')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($key->workspaceId())->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and(sentRequest($history, 4)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/api_keys/apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->and((string) sentRequest($history, 4)->getBody())->toBe('{"status":"inactive","name":"New Key Name"}')
        ->and((string) sentRequest($history, 5)->getBody())->toBe('{}');
});

test('an API key reads its workspace from scope under both API versions, the Default Workspace\'s too', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['API key'],
        (string) json_encode(apiKeyComposedShapes()['2023-06-01']),
        (string) json_encode(apiKeyComposedShapes()['Default Workspace']),
    );

    $latest = $client->withOptions(['api_version' => '2026-10-21'])->organization()->apiKeys()->retrieve('apikey_01Rj2N8SVvo6BePZj99NhmiT');
    $old = $client->organization()->apiKeys()->retrieve('apikey_01Rj2N8SVvo6BePZj99NhmiT');
    $default = $client->organization()->apiKeys()->retrieve('apikey_01Rj2N8SVvo6BePZj99NhmiT');

    expect(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2026-10-21')
        ->and($latest->workspaceId())->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($latest->toArray())->not->toHaveKey('workspace_id')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and($old->workspaceId())->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($old['workspace_id'])->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($old->toArray())->toBe(apiKeyComposedShapes()['2023-06-01'])
        // the Default Workspace's key: the old field is null, the scope has the ID
        ->and($default->workspaceId())->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($default['workspace_id'])->toBeNull()
        ->and($default->toArray())->toBe(apiKeyComposedShapes()['Default Workspace']);
});

test('an API key scoped to the organization, a workspace key, a service account\'s key and one without scope read as sent', function () {
    $shapes = apiKeyComposedShapes();
    $organization = ApiKeyResponse::from($shapes['organization scope'], meta());
    $workspace = ApiKeyResponse::from($shapes['workspace key'], meta());
    $serviceAccount = ApiKeyResponse::from($shapes['service account key'], meta());
    $unscoped = ApiKeyResponse::from($shapes['no scope'], meta());
    $admin = ApiKeyResponse::from($shapes['Admin API key'], meta());
    $untyped = ApiKeyResponse::from($shapes['no key type'], meta());

    expect($organization->scope)
        ->type->toBe('organization')
        ->workspaceId->toBeNull()
        ->and($organization->workspaceId())->toBeNull()
        ->and($organization->toArray())->toBe($shapes['organization scope'])
        ->and($workspace)
        ->principal->toBeNull()
        ->createdBy->toBeNull()
        ->expiresAt->toBeNull()
        ->partialKeyHint->toBeNull()
        ->toArray()->toBe($shapes['workspace key'])
        ->and($serviceAccount->principal)
        ->type->toBe('service_account_actor')
        ->userId->toBeNull()
        ->serviceAccountId->toBe('svac_')
        ->and($serviceAccount->toArray())->toBe($shapes['service account key'])
        ->and($admin)
        ->keyType->toBe('legacy_admin')
        ->principal->toBeNull()
        ->toArray()->toBe($shapes['Admin API key'])
        ->and($untyped->keyType)->toBeNull()
        ->and($untyped->toArray())->toBe($shapes['no key type'])
        ->and($unscoped->scope)->toBeNull()
        ->and($unscoped->workspaceId())->toBeNull()
        ->and($unscoped->toArray())->toBe($shapes['no scope']);
});

test('rate limits are looked up by model and walked page by page', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['rate limit list'],
        organizationDocsExamples()['rate limit list'],
        organizationDocsExamples()['rate limit list (2023-06-01)'],
    );

    // the guide's lookup
    $page = $client->organization()->rateLimits()->list(['model' => 'claude-opus-5-5']);
    $walked = iterator_to_array($client->organization()->rateLimits()->iterate(['group_type' => 'model_group', 'limit' => 1]), false);

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/rate_limits')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('model=claude-opus-5-5')
        ->and($page)->toBeInstanceOf(RateLimitListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(RateLimitResponse::class)
        ->id->toBe('id')
        ->type->toBe('rate_limit')
        ->models->toBe(['string'])
        ->and($page->data[0]->group)->toBeInstanceOf(RateLimitGroup::class)
        ->type->toBe('model_group')
        ->id->toBe('id')
        ->displayName->toBe('display_name')
        ->and($page->data[0]->limits[0])->toBeInstanceOf(RateLimitValue::class)
        ->type->toBe('type')
        ->value->toBe(0)
        ->and($walked)->toHaveCount(4)
        ->each->toBeInstanceOf(RateLimitResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('group_type=model_group&limit=1')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('group_type=model_group&limit=1&page=next_page');
});

test('a rate-limit entry reads its group under both API versions, 2023-06-01\'s group_type kept', function () {
    $history = [];
    $client = historyClient($history, organizationDocsExamples()['rate limit list'], organizationDocsExamples()['rate limit list (2023-06-01)']);

    $latest = $client->withOptions(['api_version' => '2026-10-21'])->organization()->rateLimits()->list();
    $old = $client->organization()->rateLimits()->list();
    [$opus, , $batch] = $old->data;

    expect(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2026-10-21')
        ->and($latest->data[0]->group->type)->toBe('model_group')
        ->and($latest->data[0]->toArray())->not->toHaveKey('group_type')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and($opus['group_type'])->toBe('model_group')
        ->and($opus->group)
        ->type->toBe('model_group')
        ->id->toBe('rlg_01Hq7YkP3mZ9dTwRx4cVbN2s')
        ->displayName->toBe('Claude Opus 5.5')
        ->and($opus->models)->toBe(['claude-opus-5-5'])
        ->and($opus->limits[0])
        ->type->toBe('requests_per_minute')
        ->value->toBe(4000)
        ->and($batch['group_type'])->toBe('batch')
        ->and($batch->group)
        ->type->toBe('batch')
        ->id->toBe('rlg_01Wn3pBz6kCg9vHtQ7mLxD5a')
        ->displayName->toBeNull()
        ->and($batch->models)->toBeNull()
        ->and($batch->limits[0])
        ->type->toBe('enqueued_batch_requests')
        ->value->toBe(500000)
        ->and($old->nextPage)->toBeNull()
        ->and($old->toArray())->toBe(json_decode(organizationDocsExamples()['rate limit list (2023-06-01)'], true));
});

test('the fake answers the organization\'s calls with the reference\'s examples, each recorded under its resource', function () {
    $fake = new ClientFake;

    $organization = $fake->organization()->retrieve();
    $users = $fake->organization()->users()->list(['roles' => ['admin']]);
    $invites = iterator_to_array($fake->organization()->invites()->iterate(), false);
    $key = $fake->organization()->apiKeys()->update('apikey_01Rj2N8SVvo6BePZj99NhmiT', ['status' => 'inactive']);
    $limits = $fake->organization()->rateLimits()->list();

    expect($organization->name)->toBe('Organization Name')
        ->and($users)->toBeInstanceOf(UserListResponse::class)
        ->hasMore->toBeFalse()
        ->and($users->data[0]->email)->toBe('user@emaildomain.com')
        ->and($invites)->toHaveCount(1)
        ->and($invites[0]->status)->toBe('pending')
        ->and($key->workspaceId())->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($limits->nextPage)->toBeNull()
        ->and($limits->data[0]->group->type)->toBe('model_group')
        ->and(DeletedUserResponse::fake()->type)->toBe('user_deleted')
        ->and(DeletedInviteResponse::fake()->type)->toBe('invite_deleted');

    $fake->assertSent(Organization::class, fn (string $method): bool => $method === 'retrieve');
    $fake->assertSent(Users::class, fn (string $method, mixed $parameters = null): bool => $method === 'list' && is_array($parameters) && ($parameters['roles'] ?? null) === ['admin']);
    $fake->assertSent(Invites::class, 1);
    $fake->assertSent(ApiKeys::class, fn (string $method, string $apiKeyId, array $parameters): bool => $apiKeyId === 'apikey_01Rj2N8SVvo6BePZj99NhmiT' && $parameters === ['status' => 'inactive']);
    $fake->assertSent(RateLimits::class, 1);
    $fake->organization()->users()->assertSent(1);
    $fake->assertNotSent(Users::class, fn (string $method): bool => $method === 'remove');
});
