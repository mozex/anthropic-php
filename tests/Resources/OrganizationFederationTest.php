<?php

declare(strict_types=1);

use Anthropic\Resources\Organization\FederationIssuers;
use Anthropic\Resources\Organization\FederationRules;
use Anthropic\Resources\Organization\FederationRuleWorkspaces;
use Anthropic\Responses\Organization\DeletedFederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\FederationIssuerJwks;
use Anthropic\Responses\Organization\FederationIssuerListResponse;
use Anthropic\Responses\Organization\FederationIssuerPollStatus;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleMatch;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Anthropic\Responses\Organization\FederationRuleTarget;
use Anthropic\Responses\Organization\FederationRuleWorkspaceListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Anthropic\Testing\ClientFake;

test('federation issuers are created, listed, walked with the archived ones page by page, retrieved, updated and archived', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['federation issuer'],
        organizationDocsExamples()['federation issuer'],
        organizationDocsExamples()['federation issuer list'],
        organizationDocsExamples()['federation issuer list'],
        organizationLastCursorPage('federation issuer list'),
        organizationDocsExamples()['federation issuer'],
        organizationDocsExamples()['federation issuer'],
        organizationDocsExamples()['federation issuer'],
        organizationDocsExamples()['federation issuer'],
    );
    $issuers = $client->organization()->federation()->issuers();

    // the reference's create, then the WIF guide's
    $created = $issuers->create(['issuer_url' => 'x', 'name' => 'x']);
    $issuers->create(['name' => 'github-actions', 'issuer_url' => 'https://token.actions.githubusercontent.com', 'jwks' => ['type' => 'discovery']]);
    // the WIF guide's list
    $page = $issuers->list(['limit' => 20]);
    $walked = iterator_to_array($issuers->iterate(['include_archived' => true]), false);
    $issuer = $issuers->retrieve('fdis_01ABCDEFabcdef0123456789XY');
    // the reference's update, then polling resumed
    $updated = $issuers->update('fdis_01ABCDEFabcdef0123456789XY', []);
    $issuers->update('fdis_01ABCDEFabcdef0123456789XY', ['jwks_polling_disabled' => false]);
    // the WIF guide's archive
    $archived = $issuers->archive('fdis_01ABCDEFabcdef0123456789XY');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/federation_issuers')
        ->and((string) sentRequest($history)->getBody())->toBe('{"issuer_url":"x","name":"x"}')
        ->and($created)->toBeInstanceOf(FederationIssuerResponse::class)
        ->id->toBe('fdis_01SDCCSbTxrXDpWc1phhtcfK')
        ->type->toBe('federation_issuer')
        ->name->toBe('github-actions')
        ->issuerUrl->toBe('https://token.actions.githubusercontent.com')
        ->checkJti->toBeTrue()
        ->maxJwtLifetimeSeconds->toBe(0)
        ->jwksPollingDisabledAt->toBe('2019-12-27T18:11:19.117Z')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->createdByActorId->toBe('created_by_actor_id')
        ->updatedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->updatedByActorId->toBe('updated_by_actor_id')
        ->archivedAt->toBe('2019-12-27T18:11:19.117Z')
        ->archivedByActorId->toBe('archived_by_actor_id')
        ->and($created->jwks)->toBeInstanceOf(FederationIssuerJwks::class)
        ->type->toBe('discovery')
        ->discoveryBase->toBe('discovery_base')
        ->caCertPem->toBe('ca_cert_pem')
        ->url->toBeNull()
        ->keys->toBeNull()
        ->and($created->pollStatus)->toBeInstanceOf(FederationIssuerPollStatus::class)
        ->consecutiveFailures->toBe(0)
        ->lastFetchedAt->toBe('2019-12-27T18:11:19.117Z')
        ->nextPollAt->toBe('2019-12-27T18:11:19.117Z')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"name":"github-actions","issuer_url":"https:\/\/token.actions.githubusercontent.com","jwks":{"type":"discovery"}}')
        ->and(sentRequest($history, 2)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/organizations/federation_issuers')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=20')
        ->and($page)->toBeInstanceOf(FederationIssuerListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(FederationIssuerResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(FederationIssuerResponse::class)
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('include_archived=true')
        ->and(sentRequest($history, 4)->getUri()->getQuery())->toBe('include_archived=true&page=next_page')
        ->and(sentRequest($history, 5)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/federation_issuers/fdis_01ABCDEFabcdef0123456789XY')
        ->and($issuer->id)->toBe('fdis_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(sentRequest($history, 6)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/federation_issuers/fdis_01ABCDEFabcdef0123456789XY')
        // no parameters go as an empty object, as the reference's example sends them
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{}')
        ->and($updated)->toBeInstanceOf(FederationIssuerResponse::class)
        ->and((string) sentRequest($history, 7)->getBody())->toBe('{"jwks_polling_disabled":false}')
        ->and(sentRequest($history, 8)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 8)->getUri()->getPath())->toBe('/v1/organizations/federation_issuers/fdis_01ABCDEFabcdef0123456789XY/archive')
        ->and((string) sentRequest($history, 8)->getBody())->toBe('{}')
        ->and($archived->archivedAt)->toBe('2019-12-27T18:11:19.117Z');
});

test('an issuer with inline keys or an explicit JWKS URL reads as sent and gains no key', function () {
    $inline = FederationIssuerResponse::from(federationComposedShapes()['inline issuer'], meta());
    $explicit = FederationIssuerResponse::from(federationComposedShapes()['explicit URL issuer'], meta());

    expect($inline)
        ->pollStatus->toBeNull()
        ->jwksPollingDisabledAt->toBeNull()
        ->archivedAt->toBeNull()
        ->archivedByActorId->toBeNull()
        ->createdByActorId->toBeNull()
        ->toArray()->toBe(federationComposedShapes()['inline issuer'])
        ->and($inline->jwks)
        ->type->toBe('inline')
        ->keys->toBe([['foo' => 'string']])
        ->discoveryBase->toBeNull()
        ->and($explicit->jwks)
        ->type->toBe('explicit_url')
        ->url->toBe('url')
        ->caCertPem->toBeNull()
        ->and($explicit->pollStatus)
        ->consecutiveFailures->toBe(0)
        ->lastFetchedAt->toBeNull()
        ->nextPollAt->toBeNull()
        ->and($explicit->toArray())->toBe(federationComposedShapes()['explicit URL issuer']);
});

test('federation rules are created with an empty match as an object, listed by issuer, walked, retrieved, updated and archived', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['federation rule'],
        organizationDocsExamples()['federation rule'],
        organizationDocsExamples()['federation rule list'],
        organizationDocsExamples()['federation rule list'],
        organizationLastCursorPage('federation rule list'),
        organizationDocsExamples()['federation rule'],
        organizationDocsExamples()['federation rule'],
        organizationDocsExamples()['federation rule'],
        organizationDocsExamples()['federation rule'],
    );
    $rules = $client->organization()->federation()->rules();

    // the reference's create, its empty match an object
    $created = $rules->create([
        'issuer_id' => 'issuer_id',
        'match' => [],
        'name' => 'x',
        'oauth_scope' => 'x',
        'target' => ['service_account_id' => 'svac_01SDCCSbTxrXDpWc1phhtcfK', 'type' => 'service_account'],
    ]);
    // the WIF guide's create
    $rules->create([
        'name' => 'gha-deploy',
        'issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY',
        'match' => ['subject_prefix' => 'repo:my-org/my-repo:ref:refs/heads/main', 'claims' => ['repository_owner' => 'my-org']],
        'target' => ['type' => 'service_account', 'service_account_id' => 'svac_01ABCDEFabcdef0123456789XY'],
        'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
        'oauth_scope' => 'workspace:developer',
        'token_lifetime_seconds' => 600,
    ]);
    // the WIF guide's list, by issuer
    $page = $rules->list(['issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY']);
    $walked = iterator_to_array($rules->iterate(['limit' => 1]), false);
    $rule = $rules->retrieve('fdrl_01ABCDEFabcdef0123456789XY');
    // the reference's update, then empty maps that go as objects
    $updated = $rules->update('fdrl_01ABCDEFabcdef0123456789XY', []);
    $rules->update('fdrl_01ABCDEFabcdef0123456789XY', ['match' => ['subject_prefix' => 'repo:my-org/my-repo:ref:refs/heads/main', 'claims' => []], 'attributes' => [], 'description' => null]);
    // the WIF guide's archive
    $archived = $rules->archive('fdrl_01ABCDEFabcdef0123456789XY');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/federation_rules')
        ->and((string) sentRequest($history)->getBody())->toBe('{"issuer_id":"issuer_id","match":{},"name":"x","oauth_scope":"x","target":{"service_account_id":"svac_01SDCCSbTxrXDpWc1phhtcfK","type":"service_account"}}')
        ->and($created)->toBeInstanceOf(FederationRuleResponse::class)
        ->id->toBe('fdrl_01SDCCSbTxrXDpWc1phhtcfK')
        ->type->toBe('federation_rule')
        ->name->toBe('prod-deploy-pipeline')
        ->description->toBe('description')
        ->issuerId->toBe('issuer_id')
        ->issuerName->toBe('issuer_name')
        ->oauthScope->toBe('oauth_scope')
        ->tokenLifetimeSeconds->toBe(0)
        ->appliesToAllWorkspaces->toBeTrue()
        ->workspaceIds->toBe(['string'])
        ->workspaceId->toBe('workspace_id')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->createdByActorId->toBe('created_by_actor_id')
        ->updatedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->updatedByActorId->toBe('updated_by_actor_id')
        ->archivedAt->toBe('2019-12-27T18:11:19.117Z')
        ->archivedByActorId->toBe('archived_by_actor_id')
        // the rule's own attributes field, read through the array
        ->and($created['attributes'])->toBe(['foo' => 'string'])
        ->and($created->match)->toBeInstanceOf(FederationRuleMatch::class)
        ->subjectPrefix->toBe('subject_prefix')
        ->claims->toBe(['foo' => 'string'])
        ->condition->toBe('condition')
        ->audience->toBe('audience')
        ->and($created->target)->toBeInstanceOf(FederationRuleTarget::class)
        ->type->toBe('service_account')
        ->serviceAccountId->toBe('svac_01SDCCSbTxrXDpWc1phhtcfK')
        ->serviceAccountName->toBe('service_account_name')
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"name":"gha-deploy","issuer_id":"fdis_01ABCDEFabcdef0123456789XY","match":{"subject_prefix":"repo:my-org\/my-repo:ref:refs\/heads\/main","claims":{"repository_owner":"my-org"}},"target":{"type":"service_account","service_account_id":"svac_01ABCDEFabcdef0123456789XY"},"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","oauth_scope":"workspace:developer","token_lifetime_seconds":600}')
        ->and(sentRequest($history, 2)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/organizations/federation_rules')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('issuer_id=fdis_01ABCDEFabcdef0123456789XY')
        ->and($page)->toBeInstanceOf(FederationRuleListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(FederationRuleResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(FederationRuleResponse::class)
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 4)->getUri()->getQuery())->toBe('limit=1&page=next_page')
        ->and(sentRequest($history, 5)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY')
        ->and($rule->id)->toBe('fdrl_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(sentRequest($history, 6)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY')
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{}')
        ->and($updated)->toBeInstanceOf(FederationRuleResponse::class)
        // empty maps go as objects, and the null clears the description
        ->and((string) sentRequest($history, 7)->getBody())->toBe('{"match":{"subject_prefix":"repo:my-org\/my-repo:ref:refs\/heads\/main","claims":{}},"attributes":{},"description":null}')
        ->and(sentRequest($history, 8)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 8)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY/archive')
        ->and((string) sentRequest($history, 8)->getBody())->toBe('{}')
        ->and($archived->archivedAt)->toBe('2019-12-27T18:11:19.117Z');
});

test('an older rule bound through its legacy workspace reads as sent, its empty list kept', function () {
    $rule = FederationRuleResponse::from(federationComposedShapes()['legacy rule'], meta());

    expect($rule)
        ->appliesToAllWorkspaces->toBeFalse()
        ->workspaceIds->toBe([])
        ->workspaceId->toBe('workspace_id')
        ->description->toBeNull()
        ->issuerName->toBeNull()
        ->archivedAt->toBeNull()
        ->toArray()->toBe(federationComposedShapes()['legacy rule'])
        ->and($rule['attributes'])->toBeNull()
        ->and($rule->match)
        ->subjectPrefix->toBe('repo:my-org/my-repo:ref:refs/heads/main')
        ->claims->toBeNull()
        ->condition->toBeNull()
        ->audience->toBeNull()
        ->and($rule->target->serviceAccountName)->toBeNull()
        // a payload with no workspace list reads it as empty and gains none
        ->and(FederationRuleResponse::from(array_diff_key(federationComposedShapes()['legacy rule'], ['workspace_ids' => true]), meta())->toArray())
        ->not->toHaveKey('workspace_ids');
});

test('a federation rule\'s workspaces are listed, walked, enabled and disabled', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['federation rule workspace list'],
        organizationDocsExamples()['federation rule workspace list'],
        organizationLastCursorPage('federation rule workspace list'),
        organizationDocsExamples()['federation rule workspace'],
        organizationDocsExamples()['deleted federation rule workspace'],
    );
    $workspaces = $client->organization()->federation()->rules()->workspaces();

    $page = $workspaces->list('fdrl_01ABCDEFabcdef0123456789XY');
    $walked = iterator_to_array($workspaces->iterate('fdrl_01ABCDEFabcdef0123456789XY'), false);
    // the reference's add
    $added = $workspaces->add('fdrl_01ABCDEFabcdef0123456789XY', ['workspace_id' => 'workspace_id']);
    $removed = $workspaces->remove('fdrl_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY/workspaces')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and($page)->toBeInstanceOf(FederationRuleWorkspaceListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(FederationRuleWorkspaceResponse::class)
        ->type->toBe('federation_rule_workspace')
        ->federationRuleId->toBe('federation_rule_id')
        ->workspaceId->toBe('workspace_id')
        ->workspaceName->toBe('workspace_name')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->createdByActorId->toBe('created_by_actor_id')
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(FederationRuleWorkspaceResponse::class)
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('page=next_page')
        ->and(sentRequest($history, 3)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY/workspaces')
        ->and((string) sentRequest($history, 3)->getBody())->toBe('{"workspace_id":"workspace_id"}')
        ->and($added)->toBeInstanceOf(FederationRuleWorkspaceResponse::class)
        ->and(sentRequest($history, 4)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 4)->getUri()->getPath())->toBe('/v1/organizations/federation_rules/fdrl_01ABCDEFabcdef0123456789XY/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->and($removed)->toBeInstanceOf(DeletedFederationRuleWorkspaceResponse::class)
        ->type->toBe('federation_rule_workspace_deleted')
        ->federationRuleId->toBe('federation_rule_id')
        ->workspaceId->toBe('workspace_id');
});

test('a workspace as enabling answers it, with no name or actor, reads as sent', function () {
    $workspace = FederationRuleWorkspaceResponse::from(federationComposedShapes()['enabled workspace'], meta());

    expect($workspace)
        ->workspaceName->toBeNull()
        ->createdByActorId->toBeNull()
        ->toArray()->toBe(federationComposedShapes()['enabled workspace']);
});

test('the fake answers every federation call with the references\' examples, each recorded under its resource', function () {
    $fake = new ClientFake;
    $issuers = $fake->organization()->federation()->issuers();
    $rules = $fake->organization()->federation()->rules();

    $issuer = $issuers->create(['name' => 'github-actions', 'issuer_url' => 'https://token.actions.githubusercontent.com', 'jwks' => ['type' => 'discovery']]);
    $issuerPage = $issuers->list();
    $allIssuers = iterator_to_array($issuers->iterate(['include_archived' => true]), false);
    $retrievedIssuer = $issuers->retrieve('fdis_01ABCDEFabcdef0123456789XY');
    $updatedIssuer = $issuers->update('fdis_01ABCDEFabcdef0123456789XY', ['jwks_polling_disabled' => false]);
    $archivedIssuer = $issuers->archive('fdis_01ABCDEFabcdef0123456789XY');
    $rule = $rules->create(['name' => 'gha-deploy', 'issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY', 'match' => []]);
    $rulePage = $rules->list(['issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY']);
    $allRules = iterator_to_array($rules->iterate(), false);
    $retrievedRule = $rules->retrieve('fdrl_01ABCDEFabcdef0123456789XY');
    $updatedRule = $rules->update('fdrl_01ABCDEFabcdef0123456789XY', ['description' => null]);
    $archivedRule = $rules->archive('fdrl_01ABCDEFabcdef0123456789XY');
    $workspacePage = $rules->workspaces()->list('fdrl_01ABCDEFabcdef0123456789XY');
    $allWorkspaces = iterator_to_array($rules->workspaces()->iterate('fdrl_01ABCDEFabcdef0123456789XY'), false);
    $enabled = $rules->workspaces()->add('fdrl_01ABCDEFabcdef0123456789XY', ['workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']);
    $disabled = $rules->workspaces()->remove('fdrl_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

    expect($issuer->name)->toBe('github-actions')
        ->and($issuerPage)->toBeInstanceOf(FederationIssuerListResponse::class)
        ->nextPage->toBeNull()
        ->and($allIssuers)->toHaveCount(1)
        ->and($retrievedIssuer->jwks->type)->toBe('discovery')
        ->and($updatedIssuer)->toBeInstanceOf(FederationIssuerResponse::class)
        ->and($archivedIssuer->archivedAt)->toBe('2019-12-27T18:11:19.117Z')
        ->and($rule->name)->toBe('prod-deploy-pipeline')
        ->and($rulePage)->toBeInstanceOf(FederationRuleListResponse::class)
        ->nextPage->toBeNull()
        ->and($allRules)->toHaveCount(1)
        ->and($retrievedRule->target->serviceAccountId)->toBe('svac_01SDCCSbTxrXDpWc1phhtcfK')
        ->and($updatedRule)->toBeInstanceOf(FederationRuleResponse::class)
        ->and($archivedRule->archivedAt)->toBe('2019-12-27T18:11:19.117Z')
        ->and($workspacePage)->toBeInstanceOf(FederationRuleWorkspaceListResponse::class)
        ->nextPage->toBeNull()
        ->and($allWorkspaces)->toHaveCount(1)
        ->and($enabled->workspaceName)->toBe('workspace_name')
        ->and($disabled->type)->toBe('federation_rule_workspace_deleted');

    // the fake records the parameters as given: the empty match turns into an object only on the wire
    $fake->assertSent(FederationIssuers::class, fn (string $method, mixed ...$args): bool => $method === 'create' && $args === [['name' => 'github-actions', 'issuer_url' => 'https://token.actions.githubusercontent.com', 'jwks' => ['type' => 'discovery']]]);
    $fake->assertSent(FederationIssuers::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['include_archived' => true]]);
    $fake->assertSent(FederationIssuers::class, fn (string $method, mixed ...$args): bool => $method === 'update' && $args === ['fdis_01ABCDEFabcdef0123456789XY', ['jwks_polling_disabled' => false]]);
    $fake->assertSent(FederationIssuers::class, fn (string $method, mixed ...$args): bool => $method === 'archive' && $args === ['fdis_01ABCDEFabcdef0123456789XY']);
    $fake->assertSent(FederationRules::class, fn (string $method, mixed ...$args): bool => $method === 'create' && $args === [['name' => 'gha-deploy', 'issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY', 'match' => []]]);
    $fake->assertSent(FederationRules::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY']]);
    $fake->assertSent(FederationRules::class, fn (string $method, mixed ...$args): bool => $method === 'retrieve' && $args === ['fdrl_01ABCDEFabcdef0123456789XY']);
    $fake->assertSent(FederationRules::class, fn (string $method, mixed ...$args): bool => $method === 'update' && $args === ['fdrl_01ABCDEFabcdef0123456789XY', ['description' => null]]);
    // iterate() calls list() with the parameters, so they're recorded even when empty
    $fake->assertSent(FederationRuleWorkspaces::class, fn (string $method, string $federationRuleId, mixed ...$rest): bool => $method === 'list' && $federationRuleId === 'fdrl_01ABCDEFabcdef0123456789XY' && $rest === [[]]);
    $fake->assertSent(FederationRuleWorkspaces::class, fn (string $method, string $federationRuleId, mixed ...$rest): bool => $method === 'add' && $rest === [['workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']]);
    $fake->assertSent(FederationRuleWorkspaces::class, fn (string $method, string $federationRuleId, mixed ...$rest): bool => $method === 'remove' && $rest === ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ']);
    $issuers->assertSent(6);
    $rules->assertSent(6);
    $rules->workspaces()->assertSent(4);
});
