<?php

declare(strict_types=1);

use Anthropic\Resources\Organization\WorkspaceMembers;
use Anthropic\Resources\Organization\WorkspaceRateLimits;
use Anthropic\Resources\Organization\Workspaces;
use Anthropic\Responses\Organization\DeletedWorkspaceMemberResponse;
use Anthropic\Responses\Organization\RateLimitGroup;
use Anthropic\Responses\Organization\WorkspaceDataResidency;
use Anthropic\Responses\Organization\WorkspaceListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitListResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitSource;
use Anthropic\Responses\Organization\WorkspaceRateLimitValue;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Anthropic\Testing\ClientFake;

test('workspaces are created, listed without the archived ones, walked with the Default Workspace page by page, retrieved, updated and archived', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['workspace'],
        organizationDocsExamples()['workspace'],
        organizationDocsExamples()['workspace list'],
        organizationDocsExamples()['workspace list'],
        organizationLastPage('workspace list'),
        organizationDocsExamples()['workspace'],
        organizationDocsExamples()['workspace'],
        organizationDocsExamples()['workspace'],
    );

    // the guide's create, then the reference's
    $created = $client->organization()->workspaces()->create(['name' => 'Production']);
    $client->organization()->workspaces()->create([
        'name' => 'x',
        'display_color' => '#6C5BB9',
        'external_key_id' => 'ekey_01SDCCSbTxrXDpWc1phhtcfK',
        'tags' => ['env' => 'prod', 'team' => 'platform'],
        'user_profile_id' => 'uprof_01SDCCSbTxrXDpWc1phhtcfK',
    ]);
    // the guide's list
    $page = $client->organization()->workspaces()->list(['limit' => 10, 'include_archived' => false]);
    $walked = iterator_to_array($client->organization()->workspaces()->iterate(['include_default' => true]), false);
    $workspace = $client->organization()->workspaces()->retrieve('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    // the reference's update
    $updated = $client->organization()->workspaces()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
        'display_color' => '#6C5BB9',
        'external_key_id' => 'ekey_01SDCCSbTxrXDpWc1phhtcfK',
        'tags' => ['env' => 'prod', 'team' => 'platform'],
        'user_profile_id' => 'uprof_01SDCCSbTxrXDpWc1phhtcfK',
    ]);
    $archived = $client->organization()->workspaces()->archive('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/workspaces')
        ->and((string) sentRequest($history)->getBody())->toBe('{"name":"Production"}')
        ->and($created)->toBeInstanceOf(WorkspaceResponse::class)
        ->id->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->type->toBe('workspace')
        ->name->toBe('Workspace Name')
        ->displayColor->toBe('#6C5BB9')
        ->tags->toBe(['env' => 'prod', 'team' => 'platform'])
        ->compartmentId->toBe('f8a7b6c5-4d3e-4f1a-8b9c-0d1e2f3a4b5c')
        ->externalKeyId->toBe('ekey_01SDCCSbTxrXDpWc1phhtcfK')
        ->userProfileId->toBe('uprof_01SDCCSbTxrXDpWc1phhtcfK')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->archivedAt->toBe('2024-11-01T23:59:27.427722Z')
        ->and($created->dataResidency)->toBeInstanceOf(WorkspaceDataResidency::class)
        ->allowedInferenceGeos->toBe('unrestricted')
        ->defaultInferenceGeo->toBe('global')
        ->workspaceGeo->toBe('us')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"name":"x","display_color":"#6C5BB9","external_key_id":"ekey_01SDCCSbTxrXDpWc1phhtcfK","tags":{"env":"prod","team":"platform"},"user_profile_id":"uprof_01SDCCSbTxrXDpWc1phhtcfK"}')
        ->and(sentRequest($history, 2)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/organizations/workspaces')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=10&include_archived=false')
        ->and($page)->toBeInstanceOf(WorkspaceListResponse::class)
        ->firstId->toBe('first_id')
        ->lastId->toBe('last_id')
        ->hasMore->toBeTrue()
        ->and($page->data[0])->toBeInstanceOf(WorkspaceResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(WorkspaceResponse::class)
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('include_default=true')
        ->and(sentRequest($history, 4)->getUri()->getQuery())->toBe('include_default=true&after_id=last_id')
        ->and(sentRequest($history, 5)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($workspace->id)->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and(sentRequest($history, 6)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{"display_color":"#6C5BB9","external_key_id":"ekey_01SDCCSbTxrXDpWc1phhtcfK","tags":{"env":"prod","team":"platform"},"user_profile_id":"uprof_01SDCCSbTxrXDpWc1phhtcfK"}')
        ->and($updated)->toBeInstanceOf(WorkspaceResponse::class)
        ->and(sentRequest($history, 7)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 7)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/archive')
        // no parameters go as an empty object, as every POST without them
        ->and((string) sentRequest($history, 7)->getBody())->toBe('{}')
        ->and($archived->archivedAt)->toBe('2024-11-01T23:59:27.427722Z');
});

test('a workspace without tags, key or user profile, and one from before those fields, read as sent and gain no key', function () {
    $restricted = WorkspaceResponse::from(workspaceComposedShapes()['restricted'], meta());
    $older = WorkspaceResponse::from(workspaceComposedShapes()['older'], meta());

    expect($restricted)
        ->archivedAt->toBeNull()
        ->externalKeyId->toBeNull()
        ->userProfileId->toBeNull()
        ->tags->toBe([])
        ->toArray()->toBe(workspaceComposedShapes()['restricted'])
        ->and($restricted->dataResidency)
        ->allowedInferenceGeos->toBe(['us'])
        ->defaultInferenceGeo->toBe('us')
        ->and($restricted['tags'])->toBe([])
        ->and($older)
        ->dataResidency->toBeNull()
        ->compartmentId->toBeNull()
        ->tags->toBe([])
        ->displayColor->toBe('#6C5BB9')
        ->toArray()->toBe(workspaceComposedShapes()['older'])
        ->and($older->toArray())->not->toHaveKeys(['tags', 'data_residency', 'compartment_id', 'external_key_id', 'user_profile_id']);
});

test('an empty tags map or data residency goes out as an object, which the API takes for a map', function () {
    $history = [];
    $client = historyClient($history, organizationDocsExamples()['workspace'], organizationDocsExamples()['workspace']);

    $client->organization()->workspaces()->create(['name' => 'Workspace Name', 'tags' => []]);
    $client->organization()->workspaces()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['tags' => [], 'data_residency' => []]);

    expect((string) sentRequest($history)->getBody())->toBe('{"name":"Workspace Name","tags":{}}')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"tags":{},"data_residency":{}}');
});

test('a fake workspace rate limit takes limits without a source', function () {
    $limit = WorkspaceRateLimitResponse::fake(['limits' => [['type' => 'requests_per_minute', 'value' => 2000]]])->limits[0];

    expect($limit->value)->toBe(2000)
        ->and($limit->source)->toBeNull()
        ->and($limit->toArray())->toBe(['type' => 'requests_per_minute', 'value' => 2000]);
});

test('workspace members are added, listed, walked page by page, retrieved, updated and removed', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['workspace member'],
        organizationDocsExamples()['workspace member list'],
        organizationDocsExamples()['workspace member list'],
        organizationLastPage('workspace member list'),
        organizationDocsExamples()['workspace member'],
        organizationDocsExamples()['workspace member'],
        organizationDocsExamples()['deleted workspace member'],
    );
    $members = $client->organization()->workspaces()->members();

    // the guide's add, list and update
    $added = $members->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu', 'workspace_role' => 'workspace_developer']);
    $page = $members->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 10]);
    $walked = iterator_to_array($members->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 1]), false);
    $member = $members->retrieve('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu');
    $updated = $members->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu', ['workspace_role' => 'workspace_admin']);
    $removed = $members->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members')
        ->and((string) sentRequest($history)->getBody())->toBe('{"user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu","workspace_role":"workspace_developer"}')
        ->and($added)->toBeInstanceOf(WorkspaceMemberResponse::class)
        ->type->toBe('workspace_member')
        ->userId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->workspaceRole->toBe('workspace_admin')
        ->and(sentRequest($history, 1)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=10')
        ->and($page)->toBeInstanceOf(WorkspaceMemberListResponse::class)
        ->firstId->toBe('first_id')
        ->lastId->toBe('last_id')
        ->hasMore->toBeTrue()
        ->and($page->data[0])->toBeInstanceOf(WorkspaceMemberResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(WorkspaceMemberResponse::class)
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('limit=1&after_id=last_id')
        ->and(sentRequest($history, 4)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and($member->userId)->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and(sentRequest($history, 5)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and((string) sentRequest($history, 5)->getBody())->toBe('{"workspace_role":"workspace_admin"}')
        ->and($updated->workspaceRole)->toBe('workspace_admin')
        ->and(sentRequest($history, 6)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/members/user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and($removed)->toBeInstanceOf(DeletedWorkspaceMemberResponse::class)
        ->type->toBe('workspace_member_deleted')
        ->userId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
});

test('a workspace\'s rate limits are listed, walked with the inherited values page by page, and set and cleared', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['workspace rate limit list'],
        organizationDocsExamples()['workspace rate limit list'],
        organizationDocsExamples()['workspace rate limit list, inherited (2023-06-01)'],
        organizationDocsExamples()['workspace rate limit (2023-06-01)'],
    );

    $page = $client->organization()->workspaces()->rateLimits()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    // the guide's include_inherited, a page at a time
    $walked = iterator_to_array($client->organization()->workspaces()->rateLimits()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['include_inherited' => true, 'limit' => 1]), false);
    // the guide's update: one limit raised, one cleared
    $entry = $client->organization()->workspaces()->rateLimits()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'rlt_01NwFawrTvAijwqn8AjKVBPS', [
        'limits' => [
            ['type' => 'requests_per_minute', 'value' => 2000],
            ['type' => 'input_tokens_per_minute', 'value' => null],
        ],
    ]);

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/rate_limits')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and($page)->toBeInstanceOf(WorkspaceRateLimitListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(WorkspaceRateLimitResponse::class)
        ->type->toBe('workspace_rate_limit')
        ->workspaceId->toBe('workspace_id')
        ->rateLimitId->toBe('rate_limit_id')
        ->models->toBe(['string'])
        ->and($page->data[0]->group)->toBeInstanceOf(RateLimitGroup::class)
        ->type->toBe('model_group')
        ->id->toBe('id')
        ->displayName->toBe('display_name')
        ->and($page->data[0]->limits[0])->toBeInstanceOf(WorkspaceRateLimitValue::class)
        ->type->toBe('type')
        ->value->toBe(0)
        ->orgLimit->toBe(0)
        ->and($page->data[0]->limits[0]->source)->toBeInstanceOf(WorkspaceRateLimitSource::class)
        ->type->toBe('workspace')
        ->and($walked)->toHaveCount(4)
        ->each->toBeInstanceOf(WorkspaceRateLimitResponse::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('include_inherited=true&limit=1')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('include_inherited=true&limit=1&page=next_page')
        ->and(sentRequest($history, 3)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/rate_limits/rlt_01NwFawrTvAijwqn8AjKVBPS')
        // the null goes out as it is: it clears the override
        ->and((string) sentRequest($history, 3)->getBody())->toBe('{"limits":[{"type":"requests_per_minute","value":2000},{"type":"input_tokens_per_minute","value":null}]}')
        ->and($entry)->toBeInstanceOf(WorkspaceRateLimitResponse::class)
        ->rateLimitId->toBe('rlt_01NwFawrTvAijwqn8AjKVBPS')
        ->limits->toHaveCount(1)
        ->and($entry->limits[0])
        ->type->toBe('requests_per_minute')
        ->value->toBe(2000)
        ->orgLimit->toBe(4000)
        ->and($entry->limits[0]->source->type)->toBe('workspace');
});

test('a workspace\'s rate-limit entry reads both API versions, its inherited values marked by source, 2023-06-01\'s group_type kept', function () {
    $history = [];
    $client = historyClient($history, organizationDocsExamples()['workspace rate limit list'], organizationDocsExamples()['workspace rate limit list, inherited (2023-06-01)']);

    $latest = $client->withOptions(['api_version' => '2026-10-21'])->organization()->workspaces()->rateLimits()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    $old = $client->organization()->workspaces()->rateLimits()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['include_inherited' => true]);
    [$opus, , $batch] = $old->data;

    expect(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2026-10-21')
        ->and($latest->data[0]->group->type)->toBe('model_group')
        ->and($latest->data[0]->toArray())->not->toHaveKey('group_type')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('include_inherited=true')
        ->and($opus['group_type'])->toBe('model_group')
        ->and($opus)
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->rateLimitId->toBe('rlt_01NwFawrTvAijwqn8AjKVBPS')
        ->models->toBe(['claude-opus-5-5'])
        ->and($opus->group)
        ->type->toBe('model_group')
        ->id->toBe('rlg_01Hq7YkP3mZ9dTwRx4cVbN2s')
        ->displayName->toBe('Claude Opus 5.5')
        ->and($opus->limits[0])
        ->type->toBe('requests_per_minute')
        ->value->toBe(1000)
        ->orgLimit->toBe(4000)
        ->and($opus->limits[0]->source->type)->toBe('workspace')
        // inherited: the organization's value, which value repeats
        ->and($opus->limits[2])
        ->type->toBe('output_tokens_per_minute')
        ->value->toBe(800000)
        ->orgLimit->toBe(800000)
        ->and($opus->limits[2]->source->type)->toBe('organization')
        ->and($batch['group_type'])->toBe('batch')
        ->and($batch->group)
        ->type->toBe('batch')
        ->displayName->toBeNull()
        ->and($batch->models)->toBeNull()
        ->and($batch->limits[0]->type)->toBe('enqueued_batch_requests')
        ->and($old->nextPage)->toBeNull()
        ->and($old->toArray())->toBe(json_decode(organizationDocsExamples()['workspace rate limit list, inherited (2023-06-01)'], true))
        // composed: a limiter the organization sets no limit on
        ->and(WorkspaceRateLimitResponse::from(workspaceComposedShapes()['no organization limit'], meta())->limits[0]->orgLimit)->toBeNull();
});

test('the fake answers the workspaces\' calls with the reference\'s examples, each recorded under its resource', function () {
    $fake = new ClientFake;

    $workspace = $fake->organization()->workspaces()->create(['name' => 'Production']);
    $workspaces = iterator_to_array($fake->organization()->workspaces()->iterate(['include_archived' => true]), false);
    $archived = $fake->organization()->workspaces()->archive('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    $member = $fake->organization()->workspaces()->members()->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu', 'workspace_role' => 'workspace_developer']);
    $members = $fake->organization()->workspaces()->members()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
    $removed = $fake->organization()->workspaces()->members()->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu');
    $limits = iterator_to_array($fake->organization()->workspaces()->rateLimits()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['include_inherited' => true]), false);
    $entry = $fake->organization()->workspaces()->rateLimits()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'rlt_01NwFawrTvAijwqn8AjKVBPS', ['limits' => [['type' => 'requests_per_minute', 'value' => 2000]]]);

    expect($workspace->name)->toBe('Workspace Name')
        ->and($workspaces)->toHaveCount(1)
        ->and($archived->archivedAt)->toBe('2024-11-01T23:59:27.427722Z')
        ->and($member->workspaceRole)->toBe('workspace_admin')
        ->and($members)->toBeInstanceOf(WorkspaceMemberListResponse::class)
        ->hasMore->toBeFalse()
        ->and($removed->type)->toBe('workspace_member_deleted')
        ->and($limits)->toHaveCount(1)
        ->and($limits[0]->limits[0]->source->type)->toBe('workspace')
        ->and($entry)->toBeInstanceOf(WorkspaceRateLimitResponse::class);

    $fake->assertSent(Workspaces::class, fn (string $method, mixed ...$args): bool => $method === 'create' && $args === [['name' => 'Production']]);
    $fake->assertSent(Workspaces::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['include_archived' => true]]);
    $fake->assertSent(Workspaces::class, fn (string $method, mixed ...$args): bool => $method === 'archive' && $args === ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']);
    $fake->assertSent(WorkspaceMembers::class, fn (string $method, string $workspaceId, mixed ...$rest): bool => $method === 'remove' && $workspaceId === 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ' && $rest === ['user_01WxYzAbCdEfGhJkMnPqRsTu']);
    $fake->assertSent(WorkspaceRateLimits::class, fn (string $method, string $workspaceId, mixed ...$rest): bool => $method === 'update' && $rest === ['rlt_01NwFawrTvAijwqn8AjKVBPS', ['limits' => [['type' => 'requests_per_minute', 'value' => 2000]]]]);
    $fake->organization()->workspaces()->members()->assertSent(3);
    $fake->organization()->workspaces()->rateLimits()->assertSent(2);
    $fake->assertNotSent(Workspaces::class, fn (string $method): bool => $method === 'update');
});
