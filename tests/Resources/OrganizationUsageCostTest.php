<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Resources\Organization\Analytics;
use Anthropic\Resources\Organization\AnalyticsCost;
use Anthropic\Resources\Organization\AnalyticsUsage;
use Anthropic\Resources\Organization\CostReport;
use Anthropic\Resources\Organization\UsageReport;
use Anthropic\Responses\Organization\AnalyticsActor;
use Anthropic\Responses\Organization\AnalyticsActorProvider;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;
use Anthropic\Responses\Organization\AnalyticsCostMetrics;
use Anthropic\Responses\Organization\AnalyticsCostRow;
use Anthropic\Responses\Organization\AnalyticsGroup;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\AnalyticsUsageMetrics;
use Anthropic\Responses\Organization\AnalyticsUsageRow;
use Anthropic\Responses\Organization\ClaudeCodeActor;
use Anthropic\Responses\Organization\ClaudeCodeCoreMetrics;
use Anthropic\Responses\Organization\ClaudeCodeEstimatedCost;
use Anthropic\Responses\Organization\ClaudeCodeLinesOfCode;
use Anthropic\Responses\Organization\ClaudeCodeModelBreakdown;
use Anthropic\Responses\Organization\ClaudeCodeModelTokens;
use Anthropic\Responses\Organization\ClaudeCodeToolActions;
use Anthropic\Responses\Organization\ClaudeCodeUsageRecord;
use Anthropic\Responses\Organization\ClaudeCodeUsageReportResponse;
use Anthropic\Responses\Organization\CostReportBucket;
use Anthropic\Responses\Organization\CostReportResponse;
use Anthropic\Responses\Organization\CostReportResult;
use Anthropic\Responses\Organization\MessagesUsageBucket;
use Anthropic\Responses\Organization\MessagesUsageReportResponse;
use Anthropic\Responses\Organization\MessagesUsageResult;
use Anthropic\Responses\Organization\UsageCacheCreation;
use Anthropic\Responses\Organization\UsageServerToolUse;
use Anthropic\Testing\ClientFake;
use Anthropic\Testing\Resources\Organization\AnalyticsTestResource;

test('the Messages usage report is retrieved with its filters as lists and no beta, and walked bucket by bucket across pages', function () {
    $history = [];
    $client = historyClient(
        $history,
        usageCostDocsExamples()['messages usage report'],
        usageCostDocsExamples()['messages usage report'],
        usageCostLastPage('messages usage report'),
    );

    // the guide's hourly usage with filtering
    $report = $client->organization()->usageReport()->retrieveMessages([
        'starting_at' => '2025-01-15T00:00:00Z',
        'ending_at' => '2025-01-15T23:59:59Z',
        'models' => ['claude-opus-5-5'],
        'service_tiers' => ['batch'],
        'context_window' => ['0-200k'],
        'bucket_width' => '1h',
    ]);
    // the guide's daily usage by model, every page
    $buckets = iterator_to_array($client->organization()->usageReport()->iterateMessages([
        'starting_at' => '2025-01-01T00:00:00Z',
        'ending_at' => '2025-01-08T00:00:00Z',
        'group_by' => ['model'],
        'bucket_width' => '1d',
    ]), false);
    $result = $report->data[0]->results[0];

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/usage_report/messages')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('starting_at=2025-01-15T00%3A00%3A00Z&ending_at=2025-01-15T23%3A59%3A59Z&models%5B%5D=claude-opus-5-5&service_tiers%5B%5D=batch&context_window%5B%5D=0-200k&bucket_width=1h')
        ->and(sentRequest($history)->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($report)->toBeInstanceOf(MessagesUsageReportResponse::class)
        ->hasMore->toBeTrue()
        ->nextPage->toBe('page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->and($report->data[0])->toBeInstanceOf(MessagesUsageBucket::class)
        ->startingAt->toBe('2025-08-01T00:00:00Z')
        ->endingAt->toBe('2025-08-02T00:00:00Z')
        ->and($result)->toBeInstanceOf(MessagesUsageResult::class)
        ->uncachedInputTokens->toBe(1500)
        ->cacheReadInputTokens->toBe(200)
        ->outputTokens->toBe(500)
        ->accountId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->apiKeyId->toBe('apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->serviceAccountId->toBe('svac_01Hk3R9TWxq7CfQak00OiVw4')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->model->toBe('claude-opus-5-5')
        ->serviceTier->toBe('standard')
        ->contextWindow->toBe('0-200k')
        ->inferenceGeo->toBe('global')
        ->speed->toBe('standard')
        ->and($result->cacheCreation)->toBeInstanceOf(UsageCacheCreation::class)
        ->ephemeral1hInputTokens->toBe(0)
        ->ephemeral5mInputTokens->toBe(0)
        ->and($result->serverToolUse)->toBeInstanceOf(UsageServerToolUse::class)
        ->webSearchRequests->toBe(10)
        ->and($buckets)->toHaveCount(2)
        ->each->toBeInstanceOf(MessagesUsageBucket::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('starting_at=2025-01-01T00%3A00%3A00Z&ending_at=2025-01-08T00%3A00%3A00Z&group_by%5B%5D=model&bucket_width=1d')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('starting_at=2025-01-01T00%3A00%3A00Z&ending_at=2025-01-08T00%3A00%3A00Z&group_by%5B%5D=model&bucket_width=1d&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo%3D')
        ->and(sentRequest($history, 2)->hasHeader('anthropic-beta'))->toBeFalse();
});

test('an ungrouped Messages usage report reads every dimension as null, keeps a bucket without usage, and gains no key', function () {
    $attributes = usageCostComposedShapes()['ungrouped messages usage'];
    $report = MessagesUsageReportResponse::from($attributes, meta());

    expect($report->data[0]->results[0])
        ->accountId->toBeNull()
        ->apiKeyId->toBeNull()
        ->workspaceId->toBeNull()
        ->model->toBeNull()
        ->uncachedInputTokens->toBe(1500)
        ->and($report->data[1]->results)->toBe([])
        ->and($report->toArray())->toBe($attributes)
        // a result without the dimensions, as a payload that leaves them out would send it
        ->and(MessagesUsageResult::from(array_diff_key($attributes['data'][0]['results'][0], array_flip(['account_id', 'model'])))->toArray())
        ->not->toHaveKeys(['account_id', 'model']);
});

test('the Claude Code usage report is retrieved for a day and walked record by record across pages', function () {
    $history = [];
    $client = historyClient(
        $history,
        usageCostDocsExamples()['Claude Code usage report'],
        usageCostDocsExamples()['Claude Code usage report'],
        usageCostDocsExamples()['Claude Code usage report (guide)'],
    );

    // the guide's quick start
    $report = $client->organization()->usageReport()->retrieveClaudeCode(['starting_at' => '2025-09-08', 'limit' => 20]);
    $records = iterator_to_array($client->organization()->usageReport()->iterateClaudeCode(['starting_at' => '2025-09-08']), false);
    $record = $report->data[0];

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/usage_report/claude_code')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('starting_at=2025-09-08&limit=20')
        ->and(sentRequest($history)->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($report)->toBeInstanceOf(ClaudeCodeUsageReportResponse::class)
        ->hasMore->toBeTrue()
        ->nextPage->toBe('page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->and($record)->toBeInstanceOf(ClaudeCodeUsageRecord::class)
        ->date->toBe('2025-08-08T00:00:00Z')
        ->organizationId->toBe('12345678-1234-5678-1234-567812345678')
        ->customerType->toBe('api')
        ->subscriptionType->toBe('enterprise')
        ->terminalType->toBe('iTerm.app')
        ->isRemote->toBeFalse()
        ->and($record->actor)->toBeInstanceOf(ClaudeCodeActor::class)
        ->type->toBe('user_actor')
        ->emailAddress->toBe('user@emaildomain.com')
        ->apiKeyName->toBeNull()
        ->and($record->coreMetrics)->toBeInstanceOf(ClaudeCodeCoreMetrics::class)
        ->numSessions->toBe(15)
        ->commitsByClaudeCode->toBe(8)
        ->pullRequestsByClaudeCode->toBe(2)
        ->and($record->coreMetrics->linesOfCode)->toBeInstanceOf(ClaudeCodeLinesOfCode::class)
        ->added->toBe(342)
        ->removed->toBe(128)
        ->and(array_keys($record->toolActions))->toBe(['edit_tool', 'multi_edit_tool', 'notebook_edit_tool', 'write_tool'])
        ->and($record->toolActions['edit_tool'])->toBeInstanceOf(ClaudeCodeToolActions::class)
        ->accepted->toBe(25)
        ->rejected->toBe(3)
        ->and($record->modelBreakdown)->toHaveCount(2)
        ->and($record->modelBreakdown[1])->toBeInstanceOf(ClaudeCodeModelBreakdown::class)
        ->model->toBe('claude-sonnet-5-5')
        ->and($record->modelBreakdown[1]->tokens)->toBeInstanceOf(ClaudeCodeModelTokens::class)
        ->input->toBe(23100)
        ->output->toBe(5680)
        ->cacheRead->toBe(3420)
        ->cacheCreation->toBe(890)
        ->and($record->modelBreakdown[1]->estimatedCost)->toBeInstanceOf(ClaudeCodeEstimatedCost::class)
        ->amount->toBe(42)
        ->currency->toBe('USD')
        ->and($records)->toHaveCount(2)
        ->each->toBeInstanceOf(ClaudeCodeUsageRecord::class)
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('starting_at=2025-09-08&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo%3D')
        // the guide's record, from before is_remote and subscription_type were sent
        ->and($records[1])
        ->isRemote->toBeNull()
        ->subscriptionType->toBeNull()
        ->terminalType->toBe('vscode')
        ->and($records[1]->toArray())->not->toHaveKeys(['is_remote', 'subscription_type']);
});

test('an API key\'s Claude Code record names the key, and an API customer\'s null subscription type stays as it came', function () {
    $attributes = usageCostComposedShapes()['API key record'];
    $record = ClaudeCodeUsageRecord::from($attributes);

    expect($record->actor)
        ->type->toBe('api_actor')
        ->apiKeyName->toBe('api_key_name')
        ->emailAddress->toBeNull()
        ->and($record->subscriptionType)->toBeNull()
        ->and($record->toArray())->toBe($attributes);
});

test('the cost report is retrieved with no beta, its amounts kept as decimal strings, and walked bucket by bucket across pages', function () {
    $history = [];
    $client = historyClient(
        $history,
        usageCostDocsExamples()['cost report'],
        usageCostDocsExamples()['cost report'],
        usageCostLastPage('cost report'),
    );

    // the guide's basic example
    $report = $client->organization()->costReport()->retrieve([
        'starting_at' => '2025-01-01T00:00:00Z',
        'ending_at' => '2025-01-31T00:00:00Z',
        'group_by' => ['workspace_id', 'description'],
    ]);
    $buckets = iterator_to_array($client->organization()->costReport()->iterate(['starting_at' => '2025-01-01T00:00:00Z', 'limit' => 7]), false);
    $result = $report->data[0]->results[0];

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/cost_report')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('starting_at=2025-01-01T00%3A00%3A00Z&ending_at=2025-01-31T00%3A00%3A00Z&group_by%5B%5D=workspace_id&group_by%5B%5D=description')
        ->and(sentRequest($history)->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($report)->toBeInstanceOf(CostReportResponse::class)
        ->hasMore->toBeTrue()
        ->nextPage->toBe('page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->and($report->data[0])->toBeInstanceOf(CostReportBucket::class)
        ->startingAt->toBe('2025-08-01T00:00:00Z')
        ->endingAt->toBe('2025-08-02T00:00:00Z')
        ->and($result)->toBeInstanceOf(CostReportResult::class)
        ->amount->toBe('123.78912')
        ->currency->toBe('USD')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->description->toBe('Claude Opus 5.5 Usage - Input Tokens')
        ->costType->toBe('tokens')
        ->model->toBe('claude-opus-5-5')
        ->tokenType->toBe('cache_creation.ephemeral_1h_input_tokens')
        ->serviceTier->toBe('standard')
        ->contextWindow->toBe('0-200k')
        ->inferenceGeo->toBe('global')
        ->speed->toBe('standard')
        ->and($buckets)->toHaveCount(2)
        ->each->toBeInstanceOf(CostReportBucket::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('starting_at=2025-01-01T00%3A00%3A00Z&limit=7')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('starting_at=2025-01-01T00%3A00%3A00Z&limit=7&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo%3D');
});

test('a cost keeps every digit the API sent, and a data_refreshed_at of null stays null', function () {
    // composed: a padded amount, a fraction of a cent and a page no export covers yet
    $cost = json_decode(usageCostDocsExamples()['cost report'], true);
    $cost['data'][0]['results'][0]['amount'] = '41280.000000';
    $claudeCode = json_decode(usageCostDocsExamples()['Claude Code usage report'], true);
    $claudeCode['data'][0]['model_breakdown'][0]['estimated_cost']['amount'] = 186.25;
    $empty = ['data' => [], 'data_refreshed_at' => null, 'has_more' => false, 'next_page' => null];

    expect(CostReportResponse::from($cost, meta())->data[0]->results[0]->amount)->toBe('41280.000000')
        ->and(ClaudeCodeUsageReportResponse::from($claudeCode, meta())->data[0]->modelBreakdown[0]->estimatedCost->amount)->toBe(186.25)
        ->and(ClaudeCodeUsageReportResponse::from($claudeCode, meta())->toArray())->toBe($claudeCode)
        ->and(AnalyticsUsageListResponse::from($empty, meta()))
        ->dataRefreshedAt->toBeNull()
        ->toArray()->toBe($empty)
        ->and(AnalyticsCostListResponse::from($empty, meta()))
        ->dataRefreshedAt->toBeNull()
        ->toArray()->toBe($empty);
});

test('an ungrouped cost report reads every dimension as null and gains no key', function () {
    $attributes = usageCostComposedShapes()['ungrouped cost'];
    $report = CostReportResponse::from($attributes, meta());

    expect($report->data[0]->results[0])
        ->amount->toBe('123.78912')
        ->workspaceId->toBeNull()
        ->description->toBeNull()
        ->costType->toBeNull()
        ->and($report->data[1]->results)->toBe([])
        ->and($report->toArray())->toBe($attributes);
});

test('the analytics usage goes out with its beta, the filters as lists, and is walked row by row across pages', function () {
    $history = [];
    $client = historyClient(
        $history,
        usageCostDocsExamples()['analytics usage (guide)'],
        usageCostDocsExamples()['analytics usage'],
        usageCostLastPage('analytics usage'),
    );

    // the guide's quick start
    $page = $client->organization()->analytics()->usage()->list([
        'starting_at' => '2026-09-01T00:00:00Z',
        'ending_at' => '2026-09-08T00:00:00Z',
        'time_bucket_width' => '1d',
        'group_by' => ['model'],
        'limit' => 10,
    ]);
    // the guide's week for one workspace and one API key, with the usage no key authenticated
    $rows = iterator_to_array($client->organization()->analytics()->usage()->iterate([
        'starting_at' => '2026-09-01T00:00:00Z',
        'ending_at' => '2026-09-08T00:00:00Z',
        'workspace_ids' => ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'],
        'api_key_ids' => ['apikey_01Rj2N8SVvo6BePZj99NhmiT', ''],
        'group_by' => ['service_tier'],
    ]), false);
    $row = $page->data[0];

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/analytics/usage')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-09-08T00%3A00%3A00Z&time_bucket_width=1d&group_by%5B%5D=model&limit=10')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('analytics-usage-cost-2026-08-24')
        ->and(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and($page)->toBeInstanceOf(AnalyticsUsageListResponse::class)
        ->dataRefreshedAt->toBe('2026-09-18T16:02:11Z')
        ->hasMore->toBeTrue()
        ->nextPage->toBe('page_V2mQ4dkt9HcbX3pLr')
        ->and($row)->toBeInstanceOf(AnalyticsUsageRow::class)
        ->startingAt->toBe('2026-09-03T00:00:00Z')
        ->endingAt->toBe('2026-09-04T00:00:00Z')
        ->and($row->group)->toBeInstanceOf(AnalyticsGroup::class)
        ->model->toBe('claude-sonnet-5')
        ->actor->toBeNull()
        ->product->toBeNull()
        ->workspaceId->toBeNull()
        ->costType->toBeNull()
        ->and($row->usage)->toBeInstanceOf(AnalyticsUsageMetrics::class)
        ->uncachedInputTokens->toBe(1284500)
        ->cacheReadInputTokens->toBe(3200000)
        ->outputTokens->toBe(891000)
        ->totalTokens->toBe(5590800)
        ->requests->toBe(4210)
        ->and($row->usage->cacheCreation->ephemeral5mInputTokens)->toBe(215300)
        ->and($row->usage->serverToolUse->webSearchRequests)->toBe(12)
        // a usage row gains no cost dimension
        ->and($row->group->toArray())->not->toHaveKeys(['cost_type', 'token_type'])
        ->and($rows)->toHaveCount(2)
        ->each->toBeInstanceOf(AnalyticsUsageRow::class)
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-09-08T00%3A00%3A00Z&workspace_ids%5B%5D=wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ&api_key_ids%5B%5D=apikey_01Rj2N8SVvo6BePZj99NhmiT&api_key_ids%5B%5D=&group_by%5B%5D=service_tier')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-09-08T00%3A00%3A00Z&workspace_ids%5B%5D=wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ&api_key_ids%5B%5D=apikey_01Rj2N8SVvo6BePZj99NhmiT&api_key_ids%5B%5D=&group_by%5B%5D=service_tier&page=next_page')
        ->and(sentRequest($history, 2)->getHeaderLine('anthropic-beta'))->toBe('analytics-usage-cost-2026-08-24');
});

test('the analytics row reads every dimension of the reference\'s example and its user actor', function () {
    $row = AnalyticsUsageListResponse::from(json_decode(usageCostDocsExamples()['analytics usage'], true), meta())->data[0];

    expect($row->group)
        ->actorType->toBe('user_actor')
        ->apiKeyId->toBe('apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->workspaceId->toBe('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ')
        ->model->toBe('claude-opus-5-5')
        ->product->toBe('chat')
        ->serviceTier->toBe('standard')
        ->contextWindow->toBe('0-200k')
        ->inferenceGeo->toBe('global')
        ->speed->toBe('fast')
        ->userProfileId->toBe('uprof_01M33NeYUQK2WV9PpYcsPHLi')
        ->rbacGroupId->toBe('rbac_group_012rppKaSVsmTo6NqRDXQXNF')
        ->agentId->toBe('agent_01VHd3EAGJ6PLkP9LM7DDu3f')
        ->environmentId->toBe('env_017oTjuGedHtjhJauVC5xGJD')
        ->deploymentId->toBe('depl_01JFC6ihzZHtAuyHsaENdJhY')
        ->sessionId->toBe('sesn_0187kPDyNCwibNNvfaPEApCJ')
        ->slackChannelId->toBe('C0123ABCDEF')
        ->claudeTagCategory->toBe('dm')
        ->claudeTagUserId->toBe('U0123ABCDEF')
        ->claudeProjectId->toBe('claude_proj_01Nm7PqRsTuVwXyZaBcDeFgH')
        ->organizationId->toBe('12345678-1234-5678-1234-567812345678')
        ->tags->toBe(['foo' => ['foo' => 'string']])
        ->costType->toBeNull()
        ->tokenType->toBeNull()
        ->and($row->group->actor)->toBeInstanceOf(AnalyticsActor::class)
        ->type->toBe('user_actor')
        ->userId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->emailAddress->toBe('user@emaildomain.com')
        ->name->toBe('Jane Doe')
        ->deleted->toBeFalse()
        ->serviceAccountId->toBeNull()
        ->provider->toBeNull()
        ->and($row->usage)
        ->totalTokens->toBe(5375500)
        ->requests->toBe(128);
});

test('the analytics beta is sent once, beside the caller\'s own betas', function (Closure $call, string $header) {
    $history = [];
    $client = historyClient($history, usageCostDocsExamples()['analytics usage']);

    $call($client);

    expect(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe($header);
})->with([
    'in the betas parameter' => [
        fn (Client $client) => $client->organization()->analytics()->usage()->list(['starting_at' => '2026-09-01T00:00:00Z', 'betas' => ['analytics-usage-cost-2026-08-24']]),
        'analytics-usage-cost-2026-08-24',
    ],
    'in the request options' => [
        fn (Client $client) => $client->withOptions(['betas' => ['analytics-usage-cost-2026-08-24']])->organization()->analytics()->usage()->list(['starting_at' => '2026-09-01T00:00:00Z']),
        'analytics-usage-cost-2026-08-24',
    ],
    'beside another beta' => [
        fn (Client $client) => $client->organization()->analytics()->usage()->list(['starting_at' => '2026-09-01T00:00:00Z', 'betas' => ['files-api-2025-04-14']]),
        'files-api-2025-04-14,analytics-usage-cost-2026-08-24',
    ],
]);

test('the analytics cost goes out with its beta, its amounts kept as decimal strings, and is walked row by row across pages', function () {
    $history = [];
    $client = historyClient(
        $history,
        usageCostDocsExamples()['analytics cost'],
        usageCostDocsExamples()['analytics cost'],
        usageCostLastPage('analytics cost'),
    );

    // the guide's cost by model, cost type and token type
    $page = $client->organization()->analytics()->cost()->list([
        'starting_at' => '2026-09-01T00:00:00Z',
        'ending_at' => '2026-10-01T00:00:00Z',
        'group_by' => ['model', 'cost_type', 'token_type'],
    ]);
    // the guide's per-user cost by product
    $rows = iterator_to_array($client->organization()->analytics()->cost()->iterate([
        'starting_at' => '2026-09-01T00:00:00Z',
        'ending_at' => '2026-10-01T00:00:00Z',
        'group_by' => ['actor', 'product'],
        'actor_types' => ['user_actor'],
        'limit' => 100,
        'betas' => ['analytics-usage-cost-2026-08-24'],
    ]), false);
    $row = $page->data[0];

    expect(sentRequest($history)->getMethod())->toBe('GET')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/analytics/cost')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-10-01T00%3A00%3A00Z&group_by%5B%5D=model&group_by%5B%5D=cost_type&group_by%5B%5D=token_type')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('analytics-usage-cost-2026-08-24')
        ->and($page)->toBeInstanceOf(AnalyticsCostListResponse::class)
        ->dataRefreshedAt->toBe('2026-10-01T04:02:11Z')
        ->hasMore->toBeTrue()
        ->nextPage->toBe('next_page')
        ->and($row)->toBeInstanceOf(AnalyticsCostRow::class)
        ->startingAt->toBe('2026-09-01T00:00:00Z')
        ->endingAt->toBe('2026-10-01T00:00:00Z')
        ->and($row->cost)->toBeInstanceOf(AnalyticsCostMetrics::class)
        ->amount->toBe('41280.000000')
        ->listAmount->toBe('51600.000000')
        ->currency->toBe('USD')
        ->requests->toBe(128)
        ->and($row->group)
        ->costType->toBe('tokens')
        ->tokenType->toBe('cache_creation.ephemeral_1h_input_tokens')
        ->model->toBe('claude-opus-5-5')
        ->and($row->group->actor?->userId)->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')
        ->and($rows)->toHaveCount(2)
        ->each->toBeInstanceOf(AnalyticsCostRow::class)
        // the beta the caller sent once, on every page
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-beta'))->toBe('analytics-usage-cost-2026-08-24')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-10-01T00%3A00%3A00Z&group_by%5B%5D=actor&group_by%5B%5D=product&actor_types%5B%5D=user_actor&limit=100')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('starting_at=2026-09-01T00%3A00%3A00Z&ending_at=2026-10-01T00%3A00%3A00Z&group_by%5B%5D=actor&group_by%5B%5D=product&actor_types%5B%5D=user_actor&limit=100&page=next_page')
        ->and(sentRequest($history, 2)->getHeaderLine('anthropic-beta'))->toBe('analytics-usage-cost-2026-08-24');
});

test('a cost row split by cost and token type has no request count, and its abbreviated group reads the rest as null', function () {
    $attributes = json_decode(usageCostDocsExamples()['analytics cost row (guide)'], true);
    $row = AnalyticsCostRow::from($attributes);

    expect($row->cost)
        ->amount->toBe('41280.000000')
        ->requests->toBeNull()
        ->and($row->group)
        ->model->toBe('claude-opus-5')
        ->costType->toBe('tokens')
        ->tokenType->toBe('cache_read_input_tokens')
        ->actor->toBeNull()
        ->workspaceId->toBeNull()
        ->and($row->toArray())->toBe($attributes);
});

test('every kind of analytics actor reads its own fields, the others null, and gains no key', function (string $shape, Closure $expectations) {
    $attributes = usageCostComposedShapes()[$shape];
    $actor = AnalyticsActor::from($attributes);

    $expectations($actor);

    expect($actor->toArray())->toBe($attributes);
})->with([
    'deleted user' => ['deleted user', fn (AnalyticsActor $actor) => expect($actor)
        ->deleted->toBeTrue()
        ->emailAddress->toBeNull()
        ->name->toBe('Deleted User')
        ->userId->toBe('user_01WxYzAbCdEfGhJkMnPqRsTu')],
    'service account' => ['service account', fn (AnalyticsActor $actor) => expect($actor)
        ->type->toBe('service_account_actor')
        ->serviceAccountId->toBe('svac_01Hk3R9TWxq7CfQak00OiVw4')
        ->userId->toBeNull()
        ->deleted->toBeNull()],
    'API key' => ['API key', fn (AnalyticsActor $actor) => expect($actor)
        ->type->toBe('api_actor')
        ->apiKeyId->toBe('apikey_01Rj2N8SVvo6BePZj99NhmiT')
        ->provider->toBeNull()],
    'AWS identity' => ['AWS identity', fn (AnalyticsActor $actor) => expect($actor->provider)
        ->toBeInstanceOf(AnalyticsActorProvider::class)
        ->type->toBe('aws')
        ->accountId->toBe('account_id')
        ->signedPrincipal->toBe('signed_principal')
        ->subscriptionId->toBeNull()
        ->and($actor->subject)->toBe('subject')],
    'Azure identity' => ['Azure identity', fn (AnalyticsActor $actor) => expect($actor->provider)
        ->type->toBe('azure')
        ->subscriptionId->toBe('subscription_id')
        ->and($actor->subject)->toBeNull()],
    'Google Cloud identity' => ['Google Cloud identity', fn (AnalyticsActor $actor) => expect($actor->provider)
        ->type->toBe('gcp')
        ->projectNumber->toBe('project_number')],
    'OIDC identity' => ['OIDC identity', fn (AnalyticsActor $actor) => expect($actor->provider)
        ->type->toBe('oidc')
        ->issuer->toBeNull()],
]);

test('the fake answers the usage and cost calls with the references\' examples, each recorded under its resource', function () {
    $fake = new ClientFake;

    $messages = $fake->organization()->usageReport()->retrieveMessages(['starting_at' => '2025-08-01T00:00:00Z']);
    $buckets = iterator_to_array($fake->organization()->usageReport()->iterateMessages(['starting_at' => '2025-08-01T00:00:00Z']), false);
    $records = iterator_to_array($fake->organization()->usageReport()->iterateClaudeCode(['starting_at' => '2025-08-08']), false);
    $costs = $fake->organization()->costReport()->retrieve(['starting_at' => '2025-08-01T00:00:00Z']);
    $usageRows = iterator_to_array($fake->organization()->analytics()->usage()->iterate(['starting_at' => '2026-09-01T00:00:00Z']), false);
    $cost = $fake->organization()->analytics()->cost()->list(['starting_at' => '2026-09-01T00:00:00Z', 'group_by' => ['cost_type']]);

    expect($messages->data[0]->results[0]->outputTokens)->toBe(500)
        ->and($messages->hasMore)->toBeFalse()
        ->and($buckets)->toHaveCount(1)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->isRemote)->toBeFalse()
        ->and($costs->data[0]->results[0]->amount)->toBe('123.78912')
        ->and($usageRows)->toHaveCount(1)
        ->and($usageRows[0]->usage->totalTokens)->toBe(5375500)
        ->and($cost->data[0]->cost->listAmount)->toBe('51600.000000')
        ->and($fake->organization()->analytics())->toBeInstanceOf(AnalyticsTestResource::class);

    $fake->assertSent(UsageReport::class, fn (string $method, mixed ...$args): bool => $method === 'retrieveMessages' && $args === [['starting_at' => '2025-08-01T00:00:00Z']]);
    $fake->assertSent(UsageReport::class, fn (string $method, mixed ...$args): bool => $method === 'retrieveClaudeCode' && $args === [['starting_at' => '2025-08-08']]);
    $fake->assertSent(CostReport::class, fn (string $method): bool => $method === 'retrieve');
    $fake->assertSent(AnalyticsUsage::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['starting_at' => '2026-09-01T00:00:00Z']]);
    $fake->assertSent(AnalyticsCost::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['starting_at' => '2026-09-01T00:00:00Z', 'group_by' => ['cost_type']]]);
    $fake->organization()->usageReport()->assertSent(3);
    $fake->organization()->analytics()->usage()->assertSent(1);
    $fake->assertNotSent(Analytics::class);
});

test('a fake usage or cost page takes overrides at any depth', function () {
    $usage = AnalyticsUsageListResponse::fake(['data' => [['group' => ['model' => 'claude-sonnet-5'], 'usage' => ['requests' => null]]]]);
    $messages = MessagesUsageReportResponse::fake(['data' => [['results' => [['model' => 'claude-sonnet-5']]]]]);

    expect($usage->data[0]->group->model)->toBe('claude-sonnet-5')
        ->and($usage->data[0]->group->product)->toBe('chat')
        ->and($usage->data[0]->usage->requests)->toBeNull()
        ->and($messages->data[0]->results[0]->model)->toBe('claude-sonnet-5')
        ->and($messages->data[0]->results[0]->outputTokens)->toBe(500)
        ->and(ClaudeCodeUsageReportResponse::fake()->data[0]->toolActions['write_tool']->rejected)->toBe(0)
        ->and(CostReportResponse::fake()['data'][0]['results'][0]['amount'])->toBe('123.78912')
        ->and(AnalyticsCostListResponse::fake()->data[0]->group->tokenType)->toBe('cache_creation.ephemeral_1h_input_tokens');
});

test('a tags filter that can be read only once goes on every page of a walk', function () {
    $history = [];
    $client = historyClient($history, usageCostDocsExamples()['analytics usage'], usageCostLastPage('analytics usage'));
    $codes = (fn (): Generator => yield 'CC4410')();

    iterator_to_array($client->organization()->analytics()->usage()->iterate([
        'starting_at' => '2026-09-01T00:00:00Z',
        'tags' => ['claude_project' => ['cost_code' => $codes]],
        'claude_project_ids' => ['claude_proj_01Nm7PqRsTuVwXyZaBcDeFgH'],
    ]), false);

    expect(urldecode(sentRequest($history)->getUri()->getQuery()))
        ->toBe('starting_at=2026-09-01T00:00:00Z&tags[claude_project][cost_code][]=CC4410&claude_project_ids[]=claude_proj_01Nm7PqRsTuVwXyZaBcDeFgH')
        ->and(urldecode(sentRequest($history, 1)->getUri()->getQuery()))
        ->toBe('starting_at=2026-09-01T00:00:00Z&tags[claude_project][cost_code][]=CC4410&claude_project_ids[]=claude_proj_01Nm7PqRsTuVwXyZaBcDeFgH&page=next_page');
});
