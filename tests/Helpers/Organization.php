<?php

declare(strict_types=1);

/**
 * The organization reference's examples as JSON text, by operation, in `2026-10-21`'s shapes, and the rate limits
 * guide's list, in `2023-06-01`'s.
 *
 * https://platform.claude.com/docs/en/api/organization
 * https://platform.claude.com/docs/en/manage-claude/rate-limits-api#quick-start
 *
 * @return array<string, string>
 */
function organizationDocsExamples(): array
{
    $user = '{"id":"user_01WxYzAbCdEfGhJkMnPqRsTu","added_at":"2024-10-30T23:58:27.427722Z","email":"user@emaildomain.com","name":"Jane Doe","role":"admin","type":"user"}';
    $invite = '{"id":"invite_015gWxCN9Hfg2QhZwTK7Mdeu","accepted_at":"2019-12-27T18:11:19.117Z","email":"user@emaildomain.com","expires_at":"2024-11-20T23:58:27.427722Z","invited_at":"2024-10-30T23:58:27.427722Z","rbac_group_ids":["string"],"role":"admin","status":"pending","type":"invite"}';
    $apiKey = '{"id":"apikey_01Rj2N8SVvo6BePZj99NhmiT","created_at":"2024-10-30T23:58:27.427722Z","created_by":{"id":"user_01WxYzAbCdEfGhJkMnPqRsTu","type":"user"},"expires_at":"2024-10-30T23:58:27.427722Z","name":"Developer Key","partial_key_hint":"sk-ant-api03-R2D...igAA","principal":{"type":"user_actor","user_id":"user_01WxYzAbCdEfGhJkMnPqRsTu"},"scope":{"type":"workspace","workspace_id":"wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ"},"status":"active","type":"api_key"}';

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
