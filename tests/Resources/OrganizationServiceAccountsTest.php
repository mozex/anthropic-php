<?php

declare(strict_types=1);

use Anthropic\Resources\Organization\ComplianceSettings;
use Anthropic\Resources\Organization\ServiceAccounts;
use Anthropic\Resources\Organization\ServiceAccountWorkspaces;
use Anthropic\Resources\Organization\WorkspaceServiceAccounts;
use Anthropic\Responses\Organization\ComplianceSettingsResponse;
use Anthropic\Responses\Organization\ComplianceSettingsState;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\Testing\ClientFake;

test('service accounts are created, listed, walked with the archived ones page by page, retrieved, updated and archived', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['service account'],
        organizationDocsExamples()['service account list'],
        organizationDocsExamples()['service account list'],
        organizationLastCursorPage('service account list'),
        organizationDocsExamples()['service account'],
        organizationDocsExamples()['service account'],
        organizationDocsExamples()['service account'],
        organizationDocsExamples()['service account'],
    );
    $serviceAccounts = $client->organization()->serviceAccounts();

    // the WIF guide's create and list
    $created = $serviceAccounts->create(['name' => 'inference-worker', 'organization_role' => 'developer']);
    $page = $serviceAccounts->list(['limit' => 20]);
    $walked = iterator_to_array($serviceAccounts->iterate(['include_archived' => true]), false);
    $serviceAccount = $serviceAccounts->retrieve('svac_01ABCDEFabcdef0123456789XY');
    // the reference's update, then a description cleared
    $updated = $serviceAccounts->update('svac_01ABCDEFabcdef0123456789XY', []);
    $serviceAccounts->update('svac_01ABCDEFabcdef0123456789XY', ['description' => null, 'organization_role' => 'admin']);
    // the WIF guide's archive
    $archived = $serviceAccounts->archive('svac_01ABCDEFabcdef0123456789XY');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/service_accounts')
        ->and((string) sentRequest($history)->getBody())->toBe('{"name":"inference-worker","organization_role":"developer"}')
        ->and($created)->toBeInstanceOf(ServiceAccountResponse::class)
        ->id->toBe('svac_01SDCCSbTxrXDpWc1phhtcfK')
        ->type->toBe('service_account')
        ->name->toBe('ci-deploy-bot')
        ->description->toBe('description')
        ->organizationRole->toBe('admin')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->createdByActorId->toBe('created_by_actor_id')
        ->updatedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->updatedByActorId->toBe('updated_by_actor_id')
        ->archivedAt->toBe('2019-12-27T18:11:19.117Z')
        ->archivedByActorId->toBe('archived_by_actor_id')
        ->and(sentRequest($history, 1)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/service_accounts')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=20')
        ->and($page)->toBeInstanceOf(ServiceAccountListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(ServiceAccountResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(ServiceAccountResponse::class)
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('include_archived=true')
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('include_archived=true&page=next_page')
        ->and(sentRequest($history, 4)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY')
        ->and($serviceAccount->id)->toBe('svac_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(sentRequest($history, 5)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY')
        // no parameters go as an empty object, as the reference's example sends them
        ->and((string) sentRequest($history, 5)->getBody())->toBe('{}')
        ->and($updated)->toBeInstanceOf(ServiceAccountResponse::class)
        // the null goes out as it is: it clears the description
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{"description":null,"organization_role":"admin"}')
        ->and(sentRequest($history, 7)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 7)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY/archive')
        ->and((string) sentRequest($history, 7)->getBody())->toBe('{}')
        ->and($archived->archivedAt)->toBe('2019-12-27T18:11:19.117Z');
});

test('a service account never archived, with no description or creator, reads as sent and gains no key', function () {
    $active = ServiceAccountResponse::from(serviceAccountComposedShapes()['active'], meta());
    $nullable = ['archived_at', 'archived_by_actor_id', 'created_by_actor_id', 'description', 'updated_by_actor_id'];
    $without = array_diff_key(serviceAccountComposedShapes()['active'], array_flip($nullable));

    expect($active)
        ->archivedAt->toBeNull()
        ->archivedByActorId->toBeNull()
        ->createdByActorId->toBeNull()
        ->description->toBeNull()
        ->organizationRole->toBe('developer')
        ->updatedByActorId->toBe('updated_by_actor_id')
        ->toArray()->toBe(serviceAccountComposedShapes()['active'])
        ->and(ServiceAccountResponse::from($without, meta())->toArray())->toBe($without)
        ->not->toHaveKeys($nullable);
});

test('a cleared description reads as the empty string the API sends, never as none', function () {
    // composed: update()'s null clears a description, which then comes back empty
    $attributes = [...json_decode(organizationDocsExamples()['service account'], true), 'description' => ''];
    $serviceAccount = ServiceAccountResponse::from($attributes, meta());

    expect($serviceAccount->description)->toBe('')
        ->and($serviceAccount->toArray())->toBe($attributes);
});

test('a service account\'s workspaces are listed, walked page by page, added and removed', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['service account workspace member list'],
        organizationDocsExamples()['service account workspace member list'],
        organizationLastCursorPage('service account workspace member list'),
        organizationDocsExamples()['service account workspace member'],
        organizationDocsExamples()['deleted service account workspace member'],
    );
    $workspaces = $client->organization()->serviceAccounts()->workspaces();

    $page = $workspaces->list('svac_01ABCDEFabcdef0123456789XY', ['limit' => 1]);
    $walked = iterator_to_array($workspaces->iterate('svac_01ABCDEFabcdef0123456789XY', ['limit' => 1]), false);
    // the reference's add
    $added = $workspaces->add('svac_01ABCDEFabcdef0123456789XY', ['workspace_id' => 'workspace_id', 'workspace_role' => 'workspace_admin']);
    $removed = $workspaces->remove('svac_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY/workspaces')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('limit=1')
        ->and($page)->toBeInstanceOf(ServiceAccountWorkspaceMemberListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->type->toBe('service_account_workspace_member')
        ->serviceAccountId->toBe('service_account_id')
        ->workspaceId->toBe('workspace_id')
        ->workspaceRole->toBe('workspace_admin')
        ->implicit->toBeTrue()
        ->createdByActorId->toBe('created_by_actor_id')
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY/workspaces')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=1&page=next_page')
        ->and(sentRequest($history, 3)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY/workspaces')
        ->and((string) sentRequest($history, 3)->getBody())->toBe('{"workspace_id":"workspace_id","workspace_role":"workspace_admin"}')
        ->and($added)->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->and(sentRequest($history, 4)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/service_accounts/svac_01ABCDEFabcdef0123456789XY/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($removed)->toBeInstanceOf(DeletedServiceAccountWorkspaceMemberResponse::class)
        ->type->toBe('service_account_workspace_member_deleted')
        ->serviceAccountId->toBe('service_account_id')
        ->workspaceId->toBe('workspace_id');
});

test('a workspace\'s service accounts are added, listed, walked page by page, retrieved, updated and removed', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['service account workspace member'],
        organizationDocsExamples()['service account workspace member list'],
        organizationDocsExamples()['service account workspace member list'],
        organizationLastCursorPage('service account workspace member list'),
        organizationDocsExamples()['service account workspace member'],
        organizationDocsExamples()['service account workspace member'],
        organizationDocsExamples()['deleted service account workspace member'],
    );
    $serviceAccounts = $client->organization()->workspaces()->serviceAccounts();

    // the reference's add and update
    $added = $serviceAccounts->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['service_account_id' => 'service_account_id', 'workspace_role' => 'workspace_admin']);
    $page = $serviceAccounts->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 10]);
    $walked = iterator_to_array($serviceAccounts->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 1]), false);
    $member = $serviceAccounts->retrieve('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY');
    $updated = $serviceAccounts->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY', ['workspace_role' => 'workspace_admin']);
    $removed = $serviceAccounts->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/service_accounts')
        ->and((string) sentRequest($history)->getBody())->toBe('{"service_account_id":"service_account_id","workspace_role":"workspace_admin"}')
        ->and($added)->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->serviceAccountId->toBe('service_account_id')
        ->workspaceRole->toBe('workspace_admin')
        ->and(sentRequest($history, 1)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/service_accounts')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=10')
        ->and($page)->toBeInstanceOf(ServiceAccountWorkspaceMemberListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('limit=1&page=next_page')
        ->and(sentRequest($history, 4)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/service_accounts/svac_01ABCDEFabcdef0123456789XY')
        ->and($member->implicit)->toBeTrue()
        ->and(sentRequest($history, 5)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/service_accounts/svac_01ABCDEFabcdef0123456789XY')
        ->and((string) sentRequest($history, 5)->getBody())->toBe('{"workspace_role":"workspace_admin"}')
        ->and($updated->workspaceRole)->toBe('workspace_admin')
        ->and(sentRequest($history, 6)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/service_accounts/svac_01ABCDEFabcdef0123456789XY')
        ->and($removed)->toBeInstanceOf(DeletedServiceAccountWorkspaceMemberResponse::class)
        ->type->toBe('service_account_workspace_member_deleted');
});

test('an explicit membership with no recorded creator reads as sent, its implicit false kept', function () {
    $member = ServiceAccountWorkspaceMemberResponse::from(serviceAccountComposedShapes()['explicit membership'], meta());

    expect($member)
        ->implicit->toBeFalse()
        ->createdByActorId->toBeNull()
        ->workspaceRole->toBe('workspace_developer')
        ->toArray()->toBe(serviceAccountComposedShapes()['explicit membership']);
});

test('the compliance settings are retrieved, and turned on and off in the object form or the string shorthand', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['compliance settings'],
        organizationDocsExamples()['compliance settings'],
        (string) json_encode(serviceAccountComposedShapes()['compliance disabled']),
    );

    $settings = $client->organization()->complianceSettings()->retrieve();
    // the reference's update, then the string shorthand
    $enabled = $client->organization()->complianceSettings()->update(['state' => ['type' => 'enabled']]);
    $disabled = $client->organization()->complianceSettings()->update(['state' => 'disabled']);

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/compliance_settings')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and($settings)->toBeInstanceOf(ComplianceSettingsResponse::class)
        ->type->toBe('compliance_settings')
        ->and($settings->state)->toBeInstanceOf(ComplianceSettingsState::class)
        ->type->toBe('enabled')
        ->and(sentRequest($history, 1)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/compliance_settings')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"state":{"type":"enabled"}}')
        ->and($enabled->state->type)->toBe('enabled')
        // the shorthand goes out as it is; the answer has the object form
        ->and((string) sentRequest($history, 2)->getBody())->toBe('{"state":"disabled"}')
        ->and($disabled->state->type)->toBe('disabled')
        ->and($disabled->toArray())->toBe(serviceAccountComposedShapes()['compliance disabled']);
});

test('the fake\'s other service account calls answer with the right responses', function () {
    $fake = new ClientFake;

    expect($fake->organization()->serviceAccounts()->retrieve('svac_01ABCDEFabcdef0123456789XY'))->toBeInstanceOf(ServiceAccountResponse::class)
        ->and($fake->organization()->serviceAccounts()->update('svac_01ABCDEFabcdef0123456789XY', []))->toBeInstanceOf(ServiceAccountResponse::class)
        ->and($fake->organization()->serviceAccounts()->workspaces()->list('svac_01ABCDEFabcdef0123456789XY'))->toBeInstanceOf(ServiceAccountWorkspaceMemberListResponse::class)
        ->and($fake->organization()->workspaces()->serviceAccounts()->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['service_account_id' => 'svac_01ABCDEFabcdef0123456789XY', 'workspace_role' => 'workspace_developer']))->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->and($fake->organization()->workspaces()->serviceAccounts()->retrieve('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY'))->toBeInstanceOf(ServiceAccountWorkspaceMemberResponse::class)
        ->and($fake->organization()->workspaces()->serviceAccounts()->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY'))->toBeInstanceOf(DeletedServiceAccountWorkspaceMemberResponse::class);
});

test('the fake answers the service account and compliance calls with the references\' examples, each recorded under its resource', function () {
    $fake = new ClientFake;

    $serviceAccount = $fake->organization()->serviceAccounts()->create(['name' => 'inference-worker', 'organization_role' => 'developer']);
    $serviceAccounts = iterator_to_array($fake->organization()->serviceAccounts()->iterate(['include_archived' => true]), false);
    $archived = $fake->organization()->serviceAccounts()->archive('svac_01ABCDEFabcdef0123456789XY');
    $memberships = iterator_to_array($fake->organization()->serviceAccounts()->workspaces()->iterate('svac_01ABCDEFabcdef0123456789XY'), false);
    $added = $fake->organization()->serviceAccounts()->workspaces()->add('svac_01ABCDEFabcdef0123456789XY', ['workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'workspace_role' => 'workspace_developer']);
    $removed = $fake->organization()->serviceAccounts()->workspaces()->remove('svac_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    $members = $fake->organization()->workspaces()->serviceAccounts()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    $updated = $fake->organization()->workspaces()->serviceAccounts()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY', ['workspace_role' => 'workspace_developer']);
    $settings = $fake->organization()->complianceSettings()->retrieve();
    $fake->organization()->complianceSettings()->update(['state' => 'disabled']);

    expect($serviceAccount->name)->toBe('ci-deploy-bot')
        ->and($serviceAccounts)->toHaveCount(1)
        ->and($archived->archivedAt)->toBe('2019-12-27T18:11:19.117Z')
        ->and($memberships)->toHaveCount(1)
        ->and($added->implicit)->toBeTrue()
        ->and($removed->type)->toBe('service_account_workspace_member_deleted')
        ->and($members)->toBeInstanceOf(ServiceAccountWorkspaceMemberListResponse::class)
        ->nextPage->toBeNull()
        ->and($updated->workspaceRole)->toBe('workspace_admin')
        ->and($settings->state->type)->toBe('enabled');

    $fake->assertSent(ServiceAccounts::class, fn (string $method, mixed ...$args): bool => $method === 'create' && $args === [['name' => 'inference-worker', 'organization_role' => 'developer']]);
    $fake->assertSent(ServiceAccounts::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['include_archived' => true]]);
    $fake->assertSent(ServiceAccounts::class, fn (string $method, mixed ...$args): bool => $method === 'archive' && $args === ['svac_01ABCDEFabcdef0123456789XY']);
    // iterate() calls list() with the parameters, so they're recorded even when empty
    $fake->assertSent(ServiceAccountWorkspaces::class, fn (string $method, string $serviceAccountId, mixed ...$rest): bool => $method === 'list' && $serviceAccountId === 'svac_01ABCDEFabcdef0123456789XY' && $rest === [[]]);
    $fake->assertSent(ServiceAccountWorkspaces::class, fn (string $method, string $serviceAccountId, mixed ...$rest): bool => $method === 'remove' && $rest === ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']);
    $fake->assertSent(WorkspaceServiceAccounts::class, fn (string $method, string $workspaceId, mixed ...$rest): bool => $method === 'list' && $workspaceId === 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ' && $rest === []);
    $fake->assertSent(WorkspaceServiceAccounts::class, fn (string $method, string $workspaceId, mixed ...$rest): bool => $method === 'update' && $rest === ['svac_01ABCDEFabcdef0123456789XY', ['workspace_role' => 'workspace_developer']]);
    $fake->assertSent(ComplianceSettings::class, fn (string $method, mixed ...$args): bool => $method === 'update' && $args === [['state' => 'disabled']]);
    $fake->organization()->serviceAccounts()->assertSent(3);
    $fake->organization()->serviceAccounts()->workspaces()->assertSent(3);
    $fake->organization()->workspaces()->serviceAccounts()->assertSent(2);
    $fake->organization()->complianceSettings()->assertSent(2);
    $fake->assertNotSent(ServiceAccounts::class, fn (string $method): bool => $method === 'update');
});
