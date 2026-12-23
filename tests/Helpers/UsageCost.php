<?php

declare(strict_types=1);

/**
 * The usage and cost examples as JSON text: the references' examples of the legacy Messages usage report, the
 * Claude Code usage report and the legacy cost report, the Claude Code Analytics guide's response, the analytics
 * references' usage and cost examples, the analytics guide's quick-start response (its `next_page` without the
 * trailing dots the docs cut it with), and the guide's cost row grouped by cost and token type, whose abbreviated
 * `group` is composed: its `...` line dropped, so it holds only the three dimensions it shows.
 *
 * https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_messages
 * https://platform.claude.com/docs/en/api/beta/organization/usage_report/retrieve_claude_code
 * https://platform.claude.com/docs/en/api/beta/organization/cost_report/retrieve
 * https://platform.claude.com/docs/en/manage-claude/claude-code-analytics-api#response-structure
 * https://platform.claude.com/docs/en/api/beta/organization/analytics/usage/list
 * https://platform.claude.com/docs/en/api/beta/organization/analytics/cost/list
 * https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api#quick-start
 * https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api#cost-endpoint
 *
 * @return array<string, string>
 */
function usageCostDocsExamples(): array
{
    $actor = '{"deleted":false,"email_address":"user@emaildomain.com","name":"Jane Doe","type":"user_actor","user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu"}';
    // the group's dimensions in alphabetical order, split where the cost example puts cost_type and token_type
    $groupBeforeCostType = '"agent_id":"agent_01VHd3EAGJ6PLkP9LM7DDu3f","api_key_id":"apikey_01Rj2N8SVvo6BePZj99NhmiT","claude_project_id":"claude_proj_01Nm7PqRsTuVwXyZaBcDeFgH","claude_tag_category":"dm","claude_tag_user_id":"U0123ABCDEF","context_window":"0-200k"';
    $groupBetweenTypes = '"deployment_id":"depl_01JFC6ihzZHtAuyHsaENdJhY","environment_id":"env_017oTjuGedHtjhJauVC5xGJD","inference_geo":"global","model":"claude-opus-5-5","organization_id":"12345678-1234-5678-1234-567812345678","product":"chat","rbac_group_id":"rbac_group_012rppKaSVsmTo6NqRDXQXNF","service_tier":"standard","session_id":"sesn_0187kPDyNCwibNNvfaPEApCJ","slack_channel_id":"C0123ABCDEF","speed":"fast","tags":{"foo":{"foo":"string"}}';
    $groupAfterTokenType = '"user_profile_id":"uprof_01M33NeYUQK2WV9PpYcsPHLi","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"';

    return [
        'messages usage report' => '{"data":[{"ending_at":"2025-08-02T00:00:00Z","results":[{"account_id":"user_01WxYzAbCdEfGhJkMnPqRsTu","api_key_id":"apikey_01Rj2N8SVvo6BePZj99NhmiT","cache_creation":{"ephemeral_1h_input_tokens":0,"ephemeral_5m_input_tokens":0},"cache_read_input_tokens":200,"context_window":"0-200k","inference_geo":"global","model":"claude-opus-5-5","output_tokens":500,"server_tool_use":{"web_search_requests":10},"service_account_id":"svac_01Hk3R9TWxq7CfQak00OiVw4","service_tier":"standard","speed":"standard","uncached_input_tokens":1500,"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"}],"starting_at":"2025-08-01T00:00:00Z"}],"has_more":true,"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'Claude Code usage report' => '{"data":[{"actor":{"email_address":"user@emaildomain.com","type":"user_actor"},"core_metrics":{"commits_by_claude_code":8,"lines_of_code":{"added":342,"removed":128},"num_sessions":15,"pull_requests_by_claude_code":2},"customer_type":"api","date":"2025-08-08T00:00:00Z","is_remote":false,"model_breakdown":[{"estimated_cost":{"amount":186,"currency":"USD"},"model":"claude-opus-5-5","tokens":{"cache_creation":2340,"cache_read":8790,"input":45230,"output":12450}},{"estimated_cost":{"amount":42,"currency":"USD"},"model":"claude-sonnet-5-5","tokens":{"cache_creation":890,"cache_read":3420,"input":23100,"output":5680}}],"organization_id":"12345678-1234-5678-1234-567812345678","terminal_type":"iTerm.app","tool_actions":{"edit_tool":{"accepted":25,"rejected":3},"multi_edit_tool":{"accepted":12,"rejected":1},"notebook_edit_tool":{"accepted":5,"rejected":2},"write_tool":{"accepted":8,"rejected":0}},"subscription_type":"enterprise"}],"has_more":true,"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'Claude Code usage report (guide)' => '{"data":[{"date":"2025-09-08T00:00:00Z","actor":{"type":"user_actor","email_address":"developer@company.com"},"organization_id":"dc9f6c26-b22c-4831-8d01-0446bada88f1","customer_type":"api","terminal_type":"vscode","core_metrics":{"num_sessions":5,"lines_of_code":{"added":1543,"removed":892},"commits_by_claude_code":12,"pull_requests_by_claude_code":2},"tool_actions":{"edit_tool":{"accepted":45,"rejected":5},"multi_edit_tool":{"accepted":12,"rejected":2},"write_tool":{"accepted":8,"rejected":1},"notebook_edit_tool":{"accepted":3,"rejected":0}},"model_breakdown":[{"model":"claude-opus-5-5","tokens":{"input":100000,"output":35000,"cache_read":10000,"cache_creation":5000},"estimated_cost":{"currency":"USD","amount":113}}]}],"has_more":false,"next_page":null}',
        'cost report' => '{"data":[{"ending_at":"2025-08-02T00:00:00Z","results":[{"amount":"123.78912","context_window":"0-200k","cost_type":"tokens","currency":"USD","description":"Claude Opus 5.5 Usage - Input Tokens","inference_geo":"global","model":"claude-opus-5-5","service_tier":"standard","speed":"standard","token_type":"cache_creation.ephemeral_1h_input_tokens","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"}],"starting_at":"2025-08-01T00:00:00Z"}],"has_more":true,"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'analytics usage' => '{"data":[{"ending_at":"2026-10-01T00:00:00Z","group":{"actor":'.$actor.',"actor_type":"user_actor",'.$groupBeforeCostType.','.$groupBetweenTypes.','.$groupAfterTokenType.'},"starting_at":"2026-09-01T00:00:00Z","usage":{"cache_creation":{"ephemeral_1h_input_tokens":0,"ephemeral_5m_input_tokens":0},"cache_read_input_tokens":3200000,"output_tokens":891000,"requests":128,"server_tool_use":{"web_search_requests":10},"total_tokens":5375500,"uncached_input_tokens":1284500}}],"data_refreshed_at":"2026-10-01T04:02:11Z","has_more":true,"next_page":"next_page"}',
        'analytics usage (guide)' => '{"data":[{"starting_at":"2026-09-03T00:00:00Z","ending_at":"2026-09-04T00:00:00Z","group":{"product":null,"model":"claude-sonnet-5","context_window":null,"inference_geo":null,"speed":null,"slack_channel_id":null,"claude_tag_category":null,"claude_tag_user_id":null,"rbac_group_id":null,"workspace_id":null,"service_tier":null,"user_profile_id":null,"agent_id":null,"environment_id":null,"deployment_id":null,"session_id":null,"actor":null,"actor_type":null,"api_key_id":null},"usage":{"uncached_input_tokens":1284500,"cache_creation":{"ephemeral_1h_input_tokens":0,"ephemeral_5m_input_tokens":215300},"cache_read_input_tokens":3200000,"output_tokens":891000,"total_tokens":5590800,"server_tool_use":{"web_search_requests":12},"requests":4210}}],"has_more":true,"next_page":"page_V2mQ4dkt9HcbX3pLr","data_refreshed_at":"2026-09-18T16:02:11Z"}',
        'analytics cost' => '{"data":[{"cost":{"amount":"41280.000000","currency":"USD","list_amount":"51600.000000","requests":128},"ending_at":"2026-10-01T00:00:00Z","group":{"actor":'.$actor.',"actor_type":"user_actor",'.$groupBeforeCostType.',"cost_type":"tokens",'.$groupBetweenTypes.',"token_type":"cache_creation.ephemeral_1h_input_tokens",'.$groupAfterTokenType.'},"starting_at":"2026-09-01T00:00:00Z"}],"data_refreshed_at":"2026-10-01T04:02:11Z","has_more":true,"next_page":"next_page"}',
        'analytics cost row (guide)' => '{"starting_at":"2026-09-01T00:00:00Z","ending_at":"2026-10-01T00:00:00Z","group":{"model":"claude-opus-5","cost_type":"tokens","token_type":"cache_read_input_tokens"},"cost":{"currency":"USD","amount":"41280.000000","list_amount":"51600.000000","requests":null}}',
    ];
}

/**
 * A paginated example made the last page (`has_more` false, `next_page` null), so a walk ends on it. Composed: the
 * references show only a page with more after it.
 */
function usageCostLastPage(string $example): string
{
    return (string) json_encode([...json_decode(usageCostDocsExamples()[$example], true), 'has_more' => false, 'next_page' => null]);
}

/**
 * The shapes no docs example shows, composed from the examples and the references' field descriptions: a Messages
 * usage report and a cost report not grouped by anything (every dimension null), with a time bucket that had no
 * usage (no results); an API key's Claude Code record from an API customer (`subscription_type` null; the key's name
 * a placeholder); and the analytics actors other than a current user: a deleted user, a service account (the usage
 * reference's ID), an API key (the reference's ID), and federated identities from each provider, their values the
 * field names, as the references write a value they don't show.
 *
 * @return array<string, array<string, mixed>>
 */
function usageCostComposedShapes(): array
{
    $messages = json_decode(usageCostDocsExamples()['messages usage report'], true);
    $cost = json_decode(usageCostDocsExamples()['cost report'], true);
    $claudeCode = json_decode(usageCostDocsExamples()['Claude Code usage report'], true)['data'][0];
    $ungroupedResult = [...$messages['data'][0]['results'][0], ...array_fill_keys(['account_id', 'api_key_id', 'context_window', 'inference_geo', 'model', 'service_account_id', 'service_tier', 'speed', 'workspace_id'], null)];
    $ungroupedCost = [...$cost['data'][0]['results'][0], ...array_fill_keys(['context_window', 'cost_type', 'description', 'inference_geo', 'model', 'service_tier', 'speed', 'token_type', 'workspace_id'], null)];

    return [
        'ungrouped messages usage' => [
            ...$messages,
            'data' => [
                [...$messages['data'][0], 'results' => [$ungroupedResult]],
                ['ending_at' => '2025-08-03T00:00:00Z', 'results' => [], 'starting_at' => '2025-08-02T00:00:00Z'],
            ],
        ],
        'ungrouped cost' => [
            ...$cost,
            'data' => [
                [...$cost['data'][0], 'results' => [$ungroupedCost]],
                ['ending_at' => '2025-08-03T00:00:00Z', 'results' => [], 'starting_at' => '2025-08-02T00:00:00Z'],
            ],
        ],
        'API key record' => [...$claudeCode, 'actor' => ['type' => 'api_actor', 'api_key_name' => 'api_key_name'], 'subscription_type' => null],
        'deleted user' => ['type' => 'user_actor', 'deleted' => true, 'email_address' => null, 'name' => 'Deleted User', 'user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu'],
        'service account' => ['type' => 'service_account_actor', 'service_account_id' => 'svac_01Hk3R9TWxq7CfQak00OiVw4'],
        'API key' => ['type' => 'api_actor', 'api_key_id' => 'apikey_01Rj2N8SVvo6BePZj99NhmiT'],
        'AWS identity' => ['type' => 'federated_actor', 'provider' => ['type' => 'aws', 'account_id' => 'account_id', 'signed_principal' => 'signed_principal'], 'subject' => 'subject'],
        'Azure identity' => ['type' => 'federated_actor', 'provider' => ['type' => 'azure', 'subscription_id' => 'subscription_id'], 'subject' => null],
        'Google Cloud identity' => ['type' => 'federated_actor', 'provider' => ['type' => 'gcp', 'project_number' => 'project_number'], 'subject' => 'subject'],
        'OIDC identity' => ['type' => 'federated_actor', 'provider' => ['type' => 'oidc', 'issuer' => null], 'subject' => null],
    ];
}
