<?php

declare(strict_types=1);

use Anthropic\Resources\Organization\AnalyticsCost;
use Anthropic\Resources\Organization\AnalyticsUsage;
use Anthropic\Resources\Organization\ApiKeys;
use Anthropic\Resources\Organization\CostReport;
use Anthropic\Resources\Organization\ExternalKeys;
use Anthropic\Resources\Organization\FederationIssuers;
use Anthropic\Resources\Organization\FederationRules;
use Anthropic\Resources\Organization\FederationRuleWorkspaces;
use Anthropic\Resources\Organization\Invites;
use Anthropic\Resources\Organization\RateLimits;
use Anthropic\Resources\Organization\ServiceAccounts;
use Anthropic\Resources\Organization\ServiceAccountWorkspaces;
use Anthropic\Resources\Organization\UsageReport;
use Anthropic\Resources\Organization\Users;
use Anthropic\Resources\Organization\WorkspaceMembers;
use Anthropic\Resources\Organization\WorkspaceRateLimits;
use Anthropic\Resources\Organization\Workspaces;
use Anthropic\Resources\Organization\WorkspaceServiceAccounts;
use Anthropic\Testing\ClientFake;
use Anthropic\Testing\Resources\OrganizationTestResource;

test('a fake\'s walk is recorded with the ID and the filters it was given', function (string $resource, Closure $walk, array $recorded) {
    $fake = new ClientFake;

    iterator_to_array($walk($fake->organization()), false);

    $fake->assertSent($resource, 1);
    $fake->assertSent($resource, fn (string $method, mixed ...$arguments): bool => [$method, ...$arguments] === $recorded);
})->with([
    'members' => [Users::class, fn (OrganizationTestResource $organization) => $organization->users()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'invites' => [Invites::class, fn (OrganizationTestResource $organization) => $organization->invites()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'API keys' => [ApiKeys::class, fn (OrganizationTestResource $organization) => $organization->apiKeys()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'rate limits' => [RateLimits::class, fn (OrganizationTestResource $organization) => $organization->rateLimits()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'workspaces' => [Workspaces::class, fn (OrganizationTestResource $organization) => $organization->workspaces()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'a workspace\'s members' => [WorkspaceMembers::class, fn (OrganizationTestResource $organization) => $organization->workspaces()->members()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]), ['list', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]]],
    'a workspace\'s service accounts' => [WorkspaceServiceAccounts::class, fn (OrganizationTestResource $organization) => $organization->workspaces()->serviceAccounts()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]), ['list', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]]],
    'a workspace\'s rate limits' => [WorkspaceRateLimits::class, fn (OrganizationTestResource $organization) => $organization->workspaces()->rateLimits()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]), ['list', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 7]]],
    'service accounts' => [ServiceAccounts::class, fn (OrganizationTestResource $organization) => $organization->serviceAccounts()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'a service account\'s workspaces' => [ServiceAccountWorkspaces::class, fn (OrganizationTestResource $organization) => $organization->serviceAccounts()->workspaces()->iterate('svac_01ABCDEFabcdef0123456789XY', ['limit' => 7]), ['list', 'svac_01ABCDEFabcdef0123456789XY', ['limit' => 7]]],
    'federation issuers' => [FederationIssuers::class, fn (OrganizationTestResource $organization) => $organization->federation()->issuers()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'federation rules' => [FederationRules::class, fn (OrganizationTestResource $organization) => $organization->federation()->rules()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'a federation rule\'s workspaces' => [FederationRuleWorkspaces::class, fn (OrganizationTestResource $organization) => $organization->federation()->rules()->workspaces()->iterate('fdrl_01ABCDEFabcdef0123456789XY', ['limit' => 7]), ['list', 'fdrl_01ABCDEFabcdef0123456789XY', ['limit' => 7]]],
    'external keys' => [ExternalKeys::class, fn (OrganizationTestResource $organization) => $organization->externalKeys()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'the Messages usage report' => [UsageReport::class, fn (OrganizationTestResource $organization) => $organization->usageReport()->iterateMessages(['limit' => 7]), ['retrieveMessages', ['limit' => 7]]],
    'the Claude Code usage report' => [UsageReport::class, fn (OrganizationTestResource $organization) => $organization->usageReport()->iterateClaudeCode(['limit' => 7]), ['retrieveClaudeCode', ['limit' => 7]]],
    'the cost report' => [CostReport::class, fn (OrganizationTestResource $organization) => $organization->costReport()->iterate(['limit' => 7]), ['retrieve', ['limit' => 7]]],
    'the analytics usage' => [AnalyticsUsage::class, fn (OrganizationTestResource $organization) => $organization->analytics()->usage()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
    'the analytics cost' => [AnalyticsCost::class, fn (OrganizationTestResource $organization) => $organization->analytics()->cost()->iterate(['limit' => 7]), ['list', ['limit' => 7]]],
]);
