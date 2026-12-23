<?php

declare(strict_types=1);

use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Batches\BatchIndividualResponse;
use Anthropic\Responses\Batches\BatchListResponse;
use Anthropic\Responses\Batches\BatchResponse;
use Anthropic\Responses\Batches\DeletedBatchResponse;
use Anthropic\Responses\Completions\CreateResponse as CompletionsCreateResponse;
use Anthropic\Responses\Completions\CreateStreamedResponse as CompletionsCreateStreamedResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\Responses\Messages\CountTokensResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Models\ListResponse;
use Anthropic\Responses\Models\RetrieveResponse;
use Anthropic\Responses\Organization\AnalyticsActor;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\ComplianceSettingsResponse;
use Anthropic\Responses\Organization\CostReportResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Anthropic\Responses\Organization\FederationIssuerResponse;
use Anthropic\Responses\Organization\FederationRuleListResponse;
use Anthropic\Responses\Organization\FederationRuleWorkspaceResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Anthropic\Responses\Organization\RateLimitResponse;
use Anthropic\Responses\Organization\ServiceAccountListResponse;
use Anthropic\Responses\Organization\ServiceAccountWorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceMemberResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;

test('responses keep the fields they do not type', function (Closure $build, array $attributes) {
    expect($build($attributes)->toArray())->toBe($attributes);
})->with([
    // composed: future_field is no API field; it stands for one this client doesn't type yet
    'model' => [
        fn (array $attributes) => RetrieveResponse::from($attributes, meta()),
        [...modelRetrieve(), 'future_field' => ['value' => 1]],
    ],
    'model capabilities' => [
        fn (array $attributes) => RetrieveResponse::from($attributes, meta()),
        [...modelRetrieve(), 'capabilities' => [...modelRetrieve()['capabilities'], 'future_capability' => ['supported' => true]]],
    ],
    'model list' => [
        fn (array $attributes) => ListResponse::from($attributes, meta()),
        [...modelList(), 'future_field' => null],
    ],
    'batch' => [
        fn (array $attributes) => BatchResponse::from($attributes, meta()),
        [...batchResponse(), 'future_field' => 'value'],
    ],
    'batch request counts' => [
        fn (array $attributes) => BatchResponse::from($attributes, meta()),
        [...batchResponse(), 'request_counts' => [...batchResponse()['request_counts'], 'future_count' => 0]],
    ],
    'batch list' => [
        fn (array $attributes) => BatchListResponse::from($attributes, meta()),
        [...batchListResponse(), 'future_field' => 'value'],
    ],
    'deleted batch' => [
        fn (array $attributes) => DeletedBatchResponse::from($attributes, meta()),
        [...deletedBatchResponse(), 'future_field' => 'value'],
    ],
    'batch result line' => [
        fn (array $attributes) => BatchIndividualResponse::from($attributes),
        [...batchIndividualCanceledResponse(), 'future_field' => 'value'],
    ],
    'skill' => [
        fn (array $attributes) => SkillResponse::from($attributes, meta()),
        [...json_decode(skillsDocsExamples()['skill'], true), 'source' => ['type' => 'plugin', 'future_field' => 'value'], 'future_field' => 'value'],
    ],
    'skill version' => [
        fn (array $attributes) => SkillVersionResponse::from($attributes, meta()),
        [...json_decode(skillsDocsExamples()['version'], true), 'future_field' => 'value'],
    ],
    'user profile' => [
        fn (array $attributes) => UserProfileResponse::from($attributes, meta()),
        [...userProfileLegacyShape(), 'external_user_details' => [...json_decode(userProfilesDocsExamples()['profile'], true)['external_user_details'], 'future_field' => 'value'], 'future_field' => 'value'],
    ],
    'invite' => [
        fn (array $attributes) => InviteResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['invite'], true), 'future_field' => 'value'],
    ],
    'API key' => [
        fn (array $attributes) => ApiKeyResponse::from($attributes, meta()),
        [
            ...apiKeyComposedShapes()['2023-06-01'],
            'created_by' => ['id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu', 'type' => 'user', 'future_field' => 'value'],
            'principal' => ['type' => 'user_actor', 'user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu', 'future_field' => 'value'],
            'scope' => ['type' => 'workspace', 'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'future_field' => 'value'],
            'future_field' => 'value',
        ],
    ],
    'rate limit' => [
        fn (array $attributes) => RateLimitResponse::from($attributes, meta()),
        [
            ...json_decode(organizationDocsExamples()['rate limit list (2023-06-01)'], true)['data'][2],
            'group' => ['type' => 'batch', 'id' => 'rlg_01Wn3pBz6kCg9vHtQ7mLxD5a', 'future_field' => 'value'],
            'limits' => [['type' => 'enqueued_batch_requests', 'value' => 500000, 'future_field' => 'value']],
            'future_field' => 'value',
        ],
    ],
    'workspace' => [
        fn (array $attributes) => WorkspaceResponse::from($attributes, meta()),
        [
            ...json_decode(organizationDocsExamples()['workspace'], true),
            'data_residency' => ['allowed_inference_geos' => 'unrestricted', 'default_inference_geo' => 'global', 'workspace_geo' => 'us', 'future_field' => 'value'],
            'future_field' => 'value',
        ],
    ],
    'workspace member' => [
        fn (array $attributes) => WorkspaceMemberResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['workspace member'], true), 'future_field' => 'value'],
    ],
    'workspace rate limit' => [
        fn (array $attributes) => WorkspaceRateLimitResponse::from($attributes, meta()),
        [
            ...json_decode(organizationDocsExamples()['workspace rate limit list, inherited (2023-06-01)'], true)['data'][2],
            'group' => ['type' => 'batch', 'id' => 'rlg_01Wn3pBz6kCg9vHtQ7mLxD5a', 'future_field' => 'value'],
            'limits' => [['type' => 'enqueued_batch_requests', 'value' => 500000, 'org_limit' => 500000, 'source' => ['type' => 'organization', 'future_field' => 'value'], 'future_field' => 'value']],
            'future_field' => 'value',
        ],
    ],
    'service account list' => [
        fn (array $attributes) => ServiceAccountListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(organizationDocsExamples()['service account list'], true), [
            'data' => [['future_field' => 'value']],
            'future_field' => 'value',
        ]),
    ],
    'service account workspace member' => [
        fn (array $attributes) => ServiceAccountWorkspaceMemberResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['service account workspace member'], true), 'future_field' => 'value'],
    ],
    'compliance settings' => [
        fn (array $attributes) => ComplianceSettingsResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['compliance settings'], true), 'state' => ['type' => 'enabled', 'future_field' => 'value'], 'future_field' => 'value'],
    ],
    'federation issuer' => [
        fn (array $attributes) => FederationIssuerResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(organizationDocsExamples()['federation issuer'], true), [
            'jwks' => ['future_field' => 'value'],
            'poll_status' => ['future_field' => 'value'],
            'future_field' => 'value',
        ]),
    ],
    'federation rule list' => [
        fn (array $attributes) => FederationRuleListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(organizationDocsExamples()['federation rule list'], true), [
            'data' => [['match' => ['future_field' => 'value'], 'target' => ['future_field' => 'value'], 'future_field' => 'value']],
            'future_field' => 'value',
        ]),
    ],
    'federation rule workspace' => [
        fn (array $attributes) => FederationRuleWorkspaceResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['federation rule workspace'], true), 'future_field' => 'value'],
    ],
    'external key' => [
        fn (array $attributes) => ExternalKeyResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(organizationDocsExamples()['external key'], true), [
            'attachment' => ['future_field' => 'value'],
            'provider_config' => ['future_field' => 'value'],
            'future_field' => 'value',
        ]),
    ],
    'external key validation' => [
        fn (array $attributes) => ExternalKeyValidationResponse::from($attributes, meta()),
        [...json_decode(organizationDocsExamples()['external key validation'], true), 'future_field' => 'value'],
    ],
    'Messages usage report' => [
        fn (array $attributes) => MessagesUsageReportResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(usageCostDocsExamples()['messages usage report'], true), [
            'data' => [[
                'results' => [[
                    'cache_creation' => ['future_field' => 'value'],
                    'server_tool_use' => ['future_field' => 'value'],
                    'future_field' => 'value',
                ]],
                'future_field' => 'value',
            ]],
            'future_field' => 'value',
        ]),
    ],
    'Claude Code usage report' => [
        fn (array $attributes) => ClaudeCodeUsageReportResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(usageCostDocsExamples()['Claude Code usage report'], true), [
            'data' => [[
                'actor' => ['future_field' => 'value'],
                'core_metrics' => ['lines_of_code' => ['future_field' => 'value'], 'future_field' => 'value'],
                'tool_actions' => ['edit_tool' => ['future_field' => 'value']],
                'model_breakdown' => [['tokens' => ['future_field' => 'value'], 'estimated_cost' => ['future_field' => 'value'], 'future_field' => 'value']],
                'future_field' => 'value',
            ]],
            'future_field' => 'value',
        ]),
    ],
    'cost report' => [
        fn (array $attributes) => CostReportResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(usageCostDocsExamples()['cost report'], true), [
            'data' => [['results' => [['future_field' => 'value']], 'future_field' => 'value']],
            'future_field' => 'value',
        ]),
    ],
    'analytics usage' => [
        fn (array $attributes) => AnalyticsUsageListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(usageCostDocsExamples()['analytics usage'], true), [
            'data' => [[
                'group' => ['actor' => ['future_field' => 'value'], 'future_field' => 'value'],
                'usage' => ['cache_creation' => ['future_field' => 'value'], 'server_tool_use' => ['future_field' => 'value'], 'future_field' => 'value'],
                'future_field' => 'value',
            ]],
            'future_field' => 'value',
        ]),
    ],
    'analytics cost' => [
        fn (array $attributes) => AnalyticsCostListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(usageCostDocsExamples()['analytics cost'], true), [
            'data' => [['cost' => ['future_field' => 'value'], 'group' => ['future_field' => 'value'], 'future_field' => 'value']],
            'future_field' => 'value',
        ]),
    ],
    'analytics federated actor' => [
        fn (array $attributes) => AnalyticsActor::from($attributes),
        array_replace_recursive(usageCostComposedShapes()['AWS identity'], ['provider' => ['future_field' => 'value'], 'future_field' => 'value']),
    ],
    'agent' => [
        fn (array $attributes) => AgentListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(managedAgentsDocsExamples()['agent list'], true), [
            'data' => [[
                'model' => ['effort' => ['future_field' => 'value'], 'future_field' => 'value'],
                'tools' => [['default_config' => ['future_field' => 'value'], 'future_field' => 'value']],
                'execution_identity' => ['future_field' => 'value'],
                'future_field' => ['value' => 1],
            ]],
            'future_field' => 'value',
        ]),
    ],
    'environment' => [
        fn (array $attributes) => EnvironmentListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(managedAgentsDocsExamples()['environment list'], true), [
            // the live API sends `state`, which the reference doesn't name
            'data' => [['config' => ['networking' => ['future_field' => 'value'], 'future_field' => 'value'], 'state' => 'active']],
            'future_field' => 'value',
        ]),
    ],
    'session' => [
        fn (array $attributes) => SessionListResponse::from($attributes, meta()),
        array_replace_recursive(json_decode(managedAgentsDocsExamples()['session list'], true), [
            'data' => [[
                'agent' => ['model' => ['future_field' => 'value'], 'future_field' => 'value'],
                'async_tools' => ['future_field' => 'value'],
                'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '125', 'currency' => 'USD', 'future_field' => 'value'], 'future_field' => 'value'],
                'outcome_evaluations' => [['future_field' => 'value']],
                'resources' => [['future_field' => 'value'], ['checkout' => ['future_field' => 'value']]],
                'stats' => ['future_field' => 'value'],
                'usage' => ['cache_creation' => ['future_field' => 0], 'server_tool_use' => ['future_field' => 0], 'list_cost' => ['future_field' => 'value'], 'future_field' => 'value'],
                'future_field' => 'value',
            ]],
            'future_field' => 'value',
        ]),
    ],
    'deleted session' => [
        fn (array $attributes) => DeletedSessionResponse::from($attributes, meta()),
        [...json_decode(managedAgentsDocsExamples()['deleted session'], true), 'future_field' => 'value'],
    ],
    'file' => [
        fn (array $attributes) => FileResponse::from($attributes, meta()),
        [...fileResponse(), 'future_field' => 'value'],
    ],
    'file list' => [
        fn (array $attributes) => FileListResponse::from($attributes, meta()),
        [...fileListResponse(), 'future_field' => 'value'],
    ],
    'deleted file' => [
        fn (array $attributes) => DeletedFileResponse::from($attributes, meta()),
        [...deletedFileResponse(), 'future_field' => 'value'],
    ],
    'completion' => [
        fn (array $attributes) => CompletionsCreateResponse::from($attributes),
        [...completion(), 'future_field' => 'value'],
    ],
    'streamed completion' => [
        fn (array $attributes) => CompletionsCreateStreamedResponse::from($attributes),
        [...completion(), 'future_field' => 'value'],
    ],
    'count tokens' => [
        fn (array $attributes) => CountTokensResponse::from($attributes, meta()),
        [...messagesCountTokens(), 'future_field' => 'value'],
    ],
]);

test('stream events keep the fields they do not type', function () {
    // composed: no docs example
    $start = CreateStreamedResponse::from(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '', 'future_field' => 'value'], 'future_field' => 'value'])->toArray();
    $delta = CreateStreamedResponse::from([
        'type' => 'message_delta',
        'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null, 'future_field' => 'value'],
        'usage' => ['output_tokens' => 1024, 'future_field' => 'value'],
        'future_field' => ['nested' => ['value' => 1]],
    ])->toArray();

    expect($start)
        ->not->toHaveKey('content_block')
        ->toHaveKey('future_field', 'value')
        ->and($start['content_block_start'])->toHaveKey('future_field', 'value')
        ->and($delta)->toHaveKey('future_field', ['nested' => ['value' => 1]])
        ->and($delta['delta'])->toHaveKey('future_field', 'value')
        ->and($delta['usage'])->toHaveKey('future_field', 'value');
});

test('message_start keeps its usage once', function () {
    $event = CreateStreamedResponse::from(messagesCompletionStreamFirstChunk())->toArray();

    expect($event['usage'])->toMatchArray(['input_tokens' => 10, 'output_tokens' => 1])
        ->and($event['message'])->not->toHaveKey('usage');
});

test('an errored batch result keeps its inner error once, with the request id', function () {
    $result = BatchIndividualResponse::from(batchIndividualErroredResponse())->toArray();

    expect($result['result']['error'])->toBe([
        ...batchIndividualErroredResponse()['result']['error']['error'],
        'request_id' => 'req_abcdef123456',
    ]);
});
