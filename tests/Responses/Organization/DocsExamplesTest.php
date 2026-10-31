<?php

declare(strict_types=1);

use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsCostRow;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\ApiKeyListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\ComplianceSettingsResponse;
use Anthropic\Responses\Organization\CostReportResponse;
use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\DeletedFederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\DeletedServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\DeletedUserResponse;
use Anthropic\Responses\Organization\DeletedWorkspaceMemberResponse;
use Anthropic\Responses\Organization\ExternalKeyListResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Anthropic\Responses\Organization\FederationIssuerListResponse;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\InviteListResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Anthropic\Responses\Organization\OrganizationResponse;
use Anthropic\Responses\Organization\RateLimitListResponse;
use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Responses\Organization\UserResponse;
use Anthropic\Responses\Organization\WorkspaceListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberListResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitListResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;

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
    'workspace' => [WorkspaceResponse::class, 'workspace'],
    'workspace list' => [WorkspaceListResponse::class, 'workspace list'],
    'workspace member' => [WorkspaceMemberResponse::class, 'workspace member'],
    'workspace member list' => [WorkspaceMemberListResponse::class, 'workspace member list'],
    'deleted workspace member' => [DeletedWorkspaceMemberResponse::class, 'deleted workspace member'],
    'workspace rate limit' => [WorkspaceRateLimitResponse::class, 'workspace rate limit'],
    'workspace rate limit list' => [WorkspaceRateLimitListResponse::class, 'workspace rate limit list'],
    'workspace rate limit list (2023-06-01)' => [WorkspaceRateLimitListResponse::class, 'workspace rate limit list (2023-06-01)'],
    'workspace rate limit list, inherited (2023-06-01)' => [WorkspaceRateLimitListResponse::class, 'workspace rate limit list, inherited (2023-06-01)'],
    'workspace rate limit (2023-06-01)' => [WorkspaceRateLimitResponse::class, 'workspace rate limit (2023-06-01)'],
    'service account' => [ServiceAccountResponse::class, 'service account'],
    'service account list' => [ServiceAccountListResponse::class, 'service account list'],
    'service account workspace member' => [ServiceAccountWorkspaceMemberResponse::class, 'service account workspace member'],
    'service account workspace member list' => [ServiceAccountWorkspaceMemberListResponse::class, 'service account workspace member list'],
    'deleted service account workspace member' => [DeletedServiceAccountWorkspaceMemberResponse::class, 'deleted service account workspace member'],
    'compliance settings' => [ComplianceSettingsResponse::class, 'compliance settings'],
    'federation issuer' => [FederationIssuerResponse::class, 'federation issuer'],
    'federation issuer list' => [FederationIssuerListResponse::class, 'federation issuer list'],
    'federation rule' => [FederationRuleResponse::class, 'federation rule'],
    'federation rule list' => [FederationRuleListResponse::class, 'federation rule list'],
    'federation rule workspace' => [FederationRuleWorkspaceResponse::class, 'federation rule workspace'],
    'federation rule workspace list' => [FederationRuleWorkspaceListResponse::class, 'federation rule workspace list'],
    'deleted federation rule workspace' => [DeletedFederationRuleWorkspaceResponse::class, 'deleted federation rule workspace'],
    'external key' => [ExternalKeyResponse::class, 'external key'],
    'external key list' => [ExternalKeyListResponse::class, 'external key list'],
    'deleted external key' => [DeletedExternalKeyResponse::class, 'deleted external key'],
    'external key validation' => [ExternalKeyValidationResponse::class, 'external key validation'],
    'external key validation (guide)' => [ExternalKeyValidationResponse::class, 'external key validation (guide)'],
]);

test('usage and cost docs examples round-trip through toArray()', function (string $class, string $example) {
    $attributes = json_decode(usageCostDocsExamples()[$example], true);

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'Messages usage report' => [MessagesUsageReportResponse::class, 'messages usage report'],
    'Claude Code usage report' => [ClaudeCodeUsageReportResponse::class, 'Claude Code usage report'],
    'Claude Code usage report (guide)' => [ClaudeCodeUsageReportResponse::class, 'Claude Code usage report (guide)'],
    'cost report' => [CostReportResponse::class, 'cost report'],
    'analytics usage' => [AnalyticsUsageListResponse::class, 'analytics usage'],
    'analytics usage (guide)' => [AnalyticsUsageListResponse::class, 'analytics usage (guide)'],
    'analytics cost' => [AnalyticsCostListResponse::class, 'analytics cost'],
]);

test('the analytics guide\'s cost row round-trips through toArray()', function () {
    $attributes = json_decode(usageCostDocsExamples()['analytics cost row (guide)'], true);

    expect(AnalyticsCostRow::from($attributes)->toArray())->toBe($attributes);
});

test('composed usage and cost shapes round-trip through toArray()', function (string $class, string $shape) {
    $attributes = usageCostComposedShapes()[$shape];

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'ungrouped Messages usage' => [MessagesUsageReportResponse::class, 'ungrouped messages usage'],
    'ungrouped cost' => [CostReportResponse::class, 'ungrouped cost'],
]);

test('composed API keys round-trip through toArray()', function (array $attributes) {
    expect(ApiKeyResponse::from($attributes, meta())->toArray())->toBe($attributes);
})->with(fn (): array => array_map(fn (array $attributes): array => [$attributes], apiKeyComposedShapes()));

test('composed workspaces and workspace rate limits round-trip through toArray()', function (string $class, string $shape) {
    $attributes = workspaceComposedShapes()[$shape];

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'restricted workspace' => [WorkspaceResponse::class, 'restricted'],
    'older workspace' => [WorkspaceResponse::class, 'older'],
    'no organization limit' => [WorkspaceRateLimitResponse::class, 'no organization limit'],
]);

test('composed service accounts, memberships and compliance settings round-trip through toArray()', function (string $class, string $shape) {
    $attributes = serviceAccountComposedShapes()[$shape];

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'active service account' => [ServiceAccountResponse::class, 'active'],
    'explicit membership' => [ServiceAccountWorkspaceMemberResponse::class, 'explicit membership'],
    'compliance disabled' => [ComplianceSettingsResponse::class, 'compliance disabled'],
]);

test('composed federation issuers, rules and rule workspaces round-trip through toArray()', function (string $class, string $shape) {
    $attributes = federationComposedShapes()[$shape];

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'inline issuer' => [FederationIssuerResponse::class, 'inline issuer'],
    'explicit URL issuer' => [FederationIssuerResponse::class, 'explicit URL issuer'],
    'legacy rule' => [FederationRuleResponse::class, 'legacy rule'],
    'enabled workspace' => [FederationRuleWorkspaceResponse::class, 'enabled workspace'],
]);

test('composed external keys round-trip through toArray()', function (array $attributes) {
    expect(ExternalKeyResponse::from($attributes, meta())->toArray())->toBe($attributes);
})->with(fn (): array => array_map(fn (array $attributes): array => [$attributes], externalKeyComposedShapes()));

test('a fake round-trips through from()', function () {
    $key = ApiKeyResponse::fake(['name' => 'New Key Name']);

    expect(ApiKeyResponse::from($key->toArray(), meta())->toArray())->toBe($key->toArray())
        ->and($key->name)->toBe('New Key Name')
        ->and(UserListResponse::fake()->data[0]->id)->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and(InviteResponse::fake()['rbac_group_ids'])->toBe(['string'])
        ->and(RateLimitListResponse::fake(['data' => [['group_type' => 'model_group']]])->data[0]['group_type'])->toBe('model_group')
        ->and(OrganizationResponse::fake()->id)->toBe('12345678-1234-5678-1234-567812345678')
        ->and(WorkspaceResponse::fake(['tags' => ['env' => 'dev']])->tags)->toBe(['env' => 'dev', 'team' => 'platform'])
        ->and(WorkspaceRateLimitResponse::fake()->limits[0]->source->type)->toBe('workspace')
        ->and(DeletedWorkspaceMemberResponse::fake()->type)->toBe('workspace_member_deleted')
        ->and(ServiceAccountResponse::fake(['organization_role' => 'developer'])->organizationRole)->toBe('developer')
        ->and(ServiceAccountListResponse::fake()->data[0]->id)->toBe('svac_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(ServiceAccountWorkspaceMemberListResponse::fake(['data' => [['implicit' => false]]])->data[0]->implicit)->toBeFalse()
        ->and(DeletedServiceAccountWorkspaceMemberResponse::fake()->type)->toBe('service_account_workspace_member_deleted')
        ->and(ComplianceSettingsResponse::fake(['state' => ['type' => 'disabled']])->state->type)->toBe('disabled')
        ->and(FederationIssuerResponse::fake(['jwks' => ['type' => 'inline', 'keys' => [['foo' => 'string']]]])->jwks->keys)->toBe([['foo' => 'string']])
        ->and(FederationRuleListResponse::fake()->data[0]->id)->toBe('fdrl_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(FederationRuleWorkspaceListResponse::fake(['data' => [['workspace_name' => null]]])->data[0]->workspaceName)->toBeNull()
        ->and(DeletedFederationRuleWorkspaceResponse::fake()->type)->toBe('federation_rule_workspace_deleted')
        ->and(ExternalKeyResponse::fake(['provider_config' => ['type' => 'gcp', 'key_name' => 'projects/<your-project-id>/locations/<region>/keyRings/<your-keyring-name>/cryptoKeys/<your-key-name>']])->providerConfig->type)->toBe('gcp')
        ->and(ExternalKeyListResponse::fake()->nextPage)->toBeNull()
        ->and(DeletedExternalKeyResponse::fake()->id)->toBe('ekey_01AbCdEfGhIjKlMnOpQrStUv')
        ->and(ExternalKeyValidationResponse::fake(['status' => 'success', 'error' => null])->error)->toBeNull();
});
