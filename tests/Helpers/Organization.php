<?php

declare(strict_types=1);

/**
 * The organization reference's examples as JSON text, by operation, in `2026-10-21`'s shapes, and the rate limits
 * guide's organization and workspace examples, in `2023-06-01`'s. A service account's workspace membership, its
 * list and its removal are one example each: the references give the same on both sides.
 *
 * https://platform.claude.com/docs/en/api/organization
 * https://platform.claude.com/docs/en/manage-claude/rate-limits-api#quick-start
 * https://platform.claude.com/docs/en/manage-claude/rate-limits-api#workspace-rate-limits
 *
 * @return array<string, string>
 */
function organizationDocsExamples(): array
{
    $user = '{"id":"user_01WxYzAbCdEfGhJkMnPqRsTu","added_at":"2024-10-30T23:58:27.427722Z","email":"user@emaildomain.com","name":"Jane Doe","role":"admin","type":"user"}';
    $invite = '{"id":"invite_015gWxCN9Hfg2QhZwTK7Mdeu","accepted_at":"2019-12-27T18:11:19.117Z","email":"user@emaildomain.com","expires_at":"2024-11-20T23:58:27.427722Z","invited_at":"2024-10-30T23:58:27.427722Z","rbac_group_ids":["string"],"role":"admin","status":"pending","type":"invite"}';
    $apiKey = '{"id":"apikey_01Rj2N8SVvo6BePZj99NhmiT","created_at":"2024-10-30T23:58:27.427722Z","created_by":{"id":"user_01WxYzAbCdEfGhJkMnPqRsTu","type":"user"},"expires_at":"2024-10-30T23:58:27.427722Z","name":"Developer Key","partial_key_hint":"sk-ant-api03-R2D...igAA","principal":{"type":"user_actor","user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu"},"scope":{"type":"workspace","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"},"status":"active","type":"api_key"}';
    $workspace = '{"id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","archived_at":"2024-11-01T23:59:27.427722Z","compartment_id":"f8a7b6c5-4d3e-4f1a-8b9c-0d1e2f3a4b5c","created_at":"2024-10-30T23:58:27.427722Z","data_residency":{"allowed_inference_geos":"unrestricted","default_inference_geo":"global","workspace_geo":"us"},"display_color":"#6C5BB9","external_key_id":"ekey_01SDCCSbTxrXDpWc1phhtcfK","name":"Workspace Name","tags":{"env":"prod","team":"platform"},"type":"workspace","user_profile_id":"uprof_01SDCCSbTxrXDpWc1phhtcfK"}';
    $workspaceMember = '{"type":"workspace_member","user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","workspace_role":"workspace_admin"}';
    $serviceAccount = '{"id":"svac_01SDCCSbTxrXDpWc1phhtcfK","archived_at":"2019-12-27T18:11:19.117Z","archived_by_actor_id":"archived_by_actor_id","created_at":"2024-10-30T23:58:27.427722Z","created_by_actor_id":"created_by_actor_id","description":"description","name":"ci-deploy-bot","organization_role":"admin","type":"service_account","updated_at":"2024-10-30T23:58:27.427722Z","updated_by_actor_id":"updated_by_actor_id"}';
    $serviceAccountMember = '{"created_by_actor_id":"created_by_actor_id","implicit":true,"service_account_id":"service_account_id","type":"service_account_workspace_member","workspace_id":"workspace_id","workspace_role":"workspace_admin"}';
    $workspaceRateLimit = '{"group":{"id":"id","display_name":"display_name","type":"model_group"},"limits":[{"org_limit":0,"source":{"type":"workspace"},"type":"type","value":0}],"models":["string"],"rate_limit_id":"rate_limit_id","type":"workspace_rate_limit","workspace_id":"workspace_id"}';

    return [
        'organization' => '{"id":"12345678-1234-5678-1234-567812345678","name":"Organization Name","type":"organization"}',
        'user' => $user,
        'user list' => '{"data":['.$user.'],"first_id":"first_id","has_more":true,"last_id":"last_id"}',
        'deleted user' => '{"id":"user_01WxYzAbCdEfGhJkMnPqRsTu","type":"user_deleted"}',
        'invite' => $invite,
        'invite list' => '{"data":['.$invite.'],"first_id":"first_id","has_more":true,"last_id":"last_id"}',
        'deleted invite' => '{"id":"invite_015gWxCN9Hfg2QhZwTK7Mdeu","type":"invite_deleted"}',
        'API key' => $apiKey,
        'API key list' => '{"data":['.$apiKey.'],"first_id":"first_id","has_more":true,"last_id":"last_id"}',
        'rate limit list' => '{"data":[{"id":"id","group":{"id":"id","display_name":"display_name","type":"model_group"},"limits":[{"type":"type","value":0}],"models":["string"],"type":"rate_limit"}],"next_page":"next_page"}',
        'rate limit list (2023-06-01)' => '{"data":[{"id":"rlt_01NwFawrTvAijwqn8AjKVBPS","type":"rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Hq7YkP3mZ9dTwRx4cVbN2s","display_name":"Claude Opus 5.5"},"models":["claude-opus-5-5"],"limits":[{"type":"requests_per_minute","value":4000},{"type":"input_tokens_per_minute","value":10000000},{"type":"output_tokens_per_minute","value":800000}]},{"id":"rlt_016qriyigbdebqkzhMujdHkX","type":"rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Kd5wMv8nSq2LcXy6tRfJ4b","display_name":"Claude Opus 4.x"},"models":["claude-opus-4-5","claude-opus-4-5-20251101","claude-opus-4-6","claude-opus-4-7","claude-opus-4-8"],"limits":[{"type":"requests_per_minute","value":4000},{"type":"input_tokens_per_minute","value":10000000},{"type":"output_tokens_per_minute","value":800000}]},{"id":"rlt_01EyY8kq14eviKJPgepbgBH4","type":"rate_limit","group_type":"batch","group":{"type":"batch","id":"rlg_01Wn3pBz6kCg9vHtQ7mLxD5a"},"models":null,"limits":[{"type":"enqueued_batch_requests","value":500000}]}],"next_page":null}',
        'workspace' => $workspace,
        'workspace list' => '{"data":['.$workspace.'],"first_id":"first_id","has_more":true,"last_id":"last_id"}',
        'workspace member' => $workspaceMember,
        'workspace member list' => '{"data":['.$workspaceMember.'],"first_id":"first_id","has_more":true,"last_id":"last_id"}',
        'deleted workspace member' => '{"type":"workspace_member_deleted","user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"}',
        'workspace rate limit' => $workspaceRateLimit,
        'workspace rate limit list' => '{"data":['.$workspaceRateLimit.'],"next_page":"next_page"}',
        'workspace rate limit list (2023-06-01)' => '{"data":[{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_01NwFawrTvAijwqn8AjKVBPS","type":"workspace_rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Hq7YkP3mZ9dTwRx4cVbN2s","display_name":"Claude Opus 5.5"},"models":["claude-opus-5-5"],"limits":[{"type":"requests_per_minute","value":1000,"org_limit":4000,"source":{"type":"workspace"}},{"type":"input_tokens_per_minute","value":500000,"org_limit":10000000,"source":{"type":"workspace"}}]},{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_016qriyigbdebqkzhMujdHkX","type":"workspace_rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Kd5wMv8nSq2LcXy6tRfJ4b","display_name":"Claude Opus 4.x"},"models":["claude-opus-4-5","claude-opus-4-5-20251101","claude-opus-4-6","claude-opus-4-7","claude-opus-4-8"],"limits":[{"type":"requests_per_minute","value":1000,"org_limit":4000,"source":{"type":"workspace"}},{"type":"input_tokens_per_minute","value":500000,"org_limit":10000000,"source":{"type":"workspace"}}]}],"next_page":null}',
        'workspace rate limit list, inherited (2023-06-01)' => '{"data":[{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_01NwFawrTvAijwqn8AjKVBPS","type":"workspace_rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Hq7YkP3mZ9dTwRx4cVbN2s","display_name":"Claude Opus 5.5"},"models":["claude-opus-5-5"],"limits":[{"type":"requests_per_minute","value":1000,"org_limit":4000,"source":{"type":"workspace"}},{"type":"input_tokens_per_minute","value":500000,"org_limit":10000000,"source":{"type":"workspace"}},{"type":"output_tokens_per_minute","value":800000,"org_limit":800000,"source":{"type":"organization"}}]},{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_016qriyigbdebqkzhMujdHkX","type":"workspace_rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Kd5wMv8nSq2LcXy6tRfJ4b","display_name":"Claude Opus 4.x"},"models":["claude-opus-4-5","claude-opus-4-5-20251101","claude-opus-4-6","claude-opus-4-7","claude-opus-4-8"],"limits":[{"type":"requests_per_minute","value":1000,"org_limit":4000,"source":{"type":"workspace"}},{"type":"input_tokens_per_minute","value":500000,"org_limit":10000000,"source":{"type":"workspace"}},{"type":"output_tokens_per_minute","value":800000,"org_limit":800000,"source":{"type":"organization"}}]},{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_01EyY8kq14eviKJPgepbgBH4","type":"workspace_rate_limit","group_type":"batch","group":{"type":"batch","id":"rlg_01Wn3pBz6kCg9vHtQ7mLxD5a"},"models":null,"limits":[{"type":"enqueued_batch_requests","value":500000,"org_limit":500000,"source":{"type":"organization"}}]}],"next_page":null}',
        'workspace rate limit (2023-06-01)' => '{"workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ","rate_limit_id":"rlt_01NwFawrTvAijwqn8AjKVBPS","type":"workspace_rate_limit","group_type":"model_group","group":{"type":"model_group","id":"rlg_01Hq7YkP3mZ9dTwRx4cVbN2s","display_name":"Claude Opus 5.5"},"models":["claude-opus-5-5"],"limits":[{"type":"requests_per_minute","value":2000,"org_limit":4000,"source":{"type":"workspace"}}]}',
        'service account' => $serviceAccount,
        'service account list' => '{"data":['.$serviceAccount.'],"next_page":"next_page"}',
        'service account workspace member' => $serviceAccountMember,
        'service account workspace member list' => '{"data":['.$serviceAccountMember.'],"next_page":"next_page"}',
        'deleted service account workspace member' => '{"service_account_id":"service_account_id","type":"service_account_workspace_member_deleted","workspace_id":"workspace_id"}',
        'compliance settings' => '{"state":{"type":"enabled"},"type":"compliance_settings"}',
    ];
}

/**
 * An id-cursor list example made the last page (`has_more` false), so a walk ends on it. Composed: the docs show
 * only a page with more after it.
 */
function organizationLastPage(string $example): string
{
    return (string) json_encode([...json_decode(organizationDocsExamples()[$example], true), 'has_more' => false]);
}

/**
 * A `next_page` list example made the last page (`next_page` null), so a walk ends on it. Composed: the docs show
 * only a page with more after it.
 */
function organizationLastCursorPage(string $example): string
{
    return (string) json_encode([...json_decode(organizationDocsExamples()[$example], true), 'next_page' => null]);
}

/**
 * The reference's API key in the shapes no docs example shows, all composed from it and the API keys guide:
 * `2023-06-01`'s, which adds a top-level `workspace_id`; the same for a key in the Default Workspace, where that
 * `workspace_id` is null and `scope` holds the workspace's own ID; a key scoped to the organization; a workspace key,
 * with no principal and nothing else recorded; a service account's key; and a key from before `scope` was sent.
 *
 * https://platform.claude.com/docs/en/manage-claude/admin-api#api-keys
 *
 * @return array<string, array<string, mixed>>
 */
function apiKeyComposedShapes(): array
{
    $key = json_decode(organizationDocsExamples()['API key'], true);

    return [
        '2023-06-01' => [...$key, 'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'],
        'Default Workspace' => [...$key, 'workspace_id' => null],
        'organization scope' => [...$key, 'scope' => ['type' => 'organization']],
        'workspace key' => [...$key, 'created_by' => null, 'expires_at' => null, 'partial_key_hint' => null, 'principal' => null],
        // the guide's `svac_...` with its dots dropped
        'service account key' => [...$key, 'principal' => ['type' => 'service_account_actor', 'service_account_id' => 'svac_']],
        'no scope' => array_diff_key($key, ['scope' => true]),
    ];
}

/**
 * The reference's workspace in the shapes no docs example shows, composed from it and the reference's field
 * descriptions: one not archived, with no tags, key or user profile, its inference kept to a list of geos (the
 * default geo one of them); one from before data residency, tags, encryption keys and user profiles were sent;
 * and a workspace's rate-limit entry for a limiter the organization sets no limit on (`org_limit` null).
 *
 * https://platform.claude.com/docs/en/api/organization/workspaces/retrieve
 * https://platform.claude.com/docs/en/manage-claude/rate-limits-api#workspace-rate-limits
 *
 * @return array<string, array<string, mixed>>
 */
function workspaceComposedShapes(): array
{
    $workspace = json_decode(organizationDocsExamples()['workspace'], true);
    $entry = json_decode(organizationDocsExamples()['workspace rate limit (2023-06-01)'], true);

    return [
        'restricted' => [
            ...$workspace,
            'archived_at' => null,
            'data_residency' => ['allowed_inference_geos' => ['us'], 'default_inference_geo' => 'us', 'workspace_geo' => 'us'],
            'external_key_id' => null,
            'tags' => [],
            'user_profile_id' => null,
        ],
        'older' => array_diff_key($workspace, array_flip(['compartment_id', 'data_residency', 'external_key_id', 'tags', 'user_profile_id'])),
        'no organization limit' => [...$entry, 'limits' => [[...$entry['limits'][0], 'org_limit' => null]]],
    ];
}

/**
 * The service account shapes no docs example shows, composed from the references' examples and field
 * descriptions: a `developer` service account never archived, with no description and no recorded creator (each
 * null); an explicit workspace membership (`implicit` false) with no recorded creator; and compliance settings with
 * the Compliance API off.
 *
 * https://platform.claude.com/docs/en/api/organization/service_accounts/retrieve
 * https://platform.claude.com/docs/en/api/organization/workspaces/service_accounts/retrieve
 * https://platform.claude.com/docs/en/api/organization/compliance_settings/retrieve
 *
 * @return array<string, array<string, mixed>>
 */
function serviceAccountComposedShapes(): array
{
    $serviceAccount = json_decode(organizationDocsExamples()['service account'], true);
    $member = json_decode(organizationDocsExamples()['service account workspace member'], true);
    $settings = json_decode(organizationDocsExamples()['compliance settings'], true);

    return [
        'active' => [
            ...$serviceAccount,
            'archived_at' => null,
            'archived_by_actor_id' => null,
            'created_by_actor_id' => null,
            'description' => null,
            'organization_role' => 'developer',
        ],
        'explicit membership' => [...$member, 'created_by_actor_id' => null, 'implicit' => false, 'workspace_role' => 'workspace_developer'],
        'compliance disabled' => [...$settings, 'state' => ['type' => 'disabled']],
    ];
}
