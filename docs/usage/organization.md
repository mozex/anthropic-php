---
title: Admin API
weight: 12
---

The Admin API manages your organization: its members, workspaces, invites, API keys and rate limits. `$client->organization()` reaches it, with the names the official SDKs use (`users()`, `workspaces()`, `invites()`, `apiKeys()`, `rateLimits()`).

It takes an Admin API key, which starts with `sk-ant-admin`. Only a member with the admin role can create one, in the Console. It goes out in the `x-api-key` header like any other key, so build a client with it and keep that client for admin work:

```php
$admin = Anthropic::client($adminKey); // 'sk-ant-admin...'

$organization = $admin->organization()->retrieve();

$organization->id;   // '12345678-1234-5678-1234-567812345678'
$organization->name; // 'Organization Name'
```

An OAuth token with the `org:admin` scope works too, through `withAuthToken()` (see [Configuration](../reference/configuration.md#auth-token)), and so does a personal or service account key that isn't scoped to one workspace. Individual accounts have no Admin API: it needs an organization. A Claude Enterprise organization calls it with a scoped key created in claude.ai, and can use only the members and invites endpoints here. Claude Platform on AWS serves only the workspace calls: `create()`, `list()`, `retrieve()`, `update()` and `archive()`. A workspace's members and rate limits aren't available there, and neither is anything else on this page.

## Members

```php
$page = $admin->organization()->users()->list(['limit' => 10]);

foreach ($page->data as $user) {
    $user->id;      // 'user_01WxYzAbCdEfGhJkMnPqRsTu'
    $user->email;   // 'user@emaildomain.com'
    $user->name;    // 'Jane Doe'
    $user->role;    // 'admin'
    $user->addedAt; // '2024-10-30T23:58:27.427722Z'
}
```

`email` finds one member, and `roles` (`['developer', 'billing']`) keeps those whose role is in the list. To change a member's role or remove them:

```php
$user = $admin->organization()->users()->retrieve('user_01WxYzAbCdEfGhJkMnPqRsTu');

$user = $admin->organization()->users()->update('user_01WxYzAbCdEfGhJkMnPqRsTu', ['role' => 'developer']);

$removed = $admin->organization()->users()->remove('user_01WxYzAbCdEfGhJkMnPqRsTu');
$removed->type; // 'user_deleted'
```

A Console organization takes `user`, `developer`, `billing` or `claude_code_user` as the new role. `admin` can't be given through the API. A Claude Enterprise organization takes `user` or `managed`.

## Invites

```php
$invite = $admin->organization()->invites()->create([
    'email' => 'user@example.com',
    'role' => 'developer',
]);

$invite->id;           // 'invite_015gWxCN9Hfg2QhZwTK7Mdeu'
$invite->status;       // 'pending', 'accepted', 'expired' or 'deleted'
$invite->expiresAt;    // '2024-11-20T23:58:27.427722Z'
$invite->acceptedAt;   // null until it's accepted
$invite->rbacGroupIds; // [] unless the invite puts the user in RBAC groups
```

On a plan with a fixed number of seats, an invite takes a free seat, and the request fails with a 400 when none is left. A Claude Enterprise organization can send `rbac_group_ids` to place the user in RBAC groups once they accept.

```php
$page = $admin->organization()->invites()->list(['statuses' => ['pending']]);

$admin->organization()->invites()->delete('invite_015gWxCN9Hfg2QhZwTK7Mdeu');
```

`list()` filters by `email`, `roles` and `statuses` (`pending`, `accepted` or `expired`). Only a pending invite can be deleted.

## API keys

```php
$page = $admin->organization()->apiKeys()->list([
    'status' => 'active',
    'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
]);

$key = $admin->organization()->apiKeys()->retrieve('apikey_01Rj2N8SVvo6BePZj99NhmiT');

$key->name;             // 'Developer Key'
$key->status;           // 'active', 'inactive', 'archived' or 'expired'
$key->partialKeyHint;   // 'sk-ant-api03-R2D...igAA'
$key->expiresAt;        // null when it never expires
$key->createdBy?->id;   // 'user_01WxYzAbCdEfGhJkMnPqRsTu', null when the creator isn't recorded
$key->principal?->type; // 'user_actor' or 'service_account_actor', null for a workspace key
$key->scope?->type;     // 'workspace' or 'organization'
$key->workspaceId();    // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
```

The list also filters by `created_by_user_id`. You can rename a key or change its status, but the API has no call to create one:

```php
$key = $admin->organization()->apiKeys()->update('apikey_01Rj2N8SVvo6BePZj99NhmiT', [
    'status' => 'inactive',
    'name' => 'New Key Name',
]);
```

### The key's workspace

`scope` says where a key belongs: `['type' => 'workspace', 'workspace_id' => ...]` for a key bound to one workspace, or `['type' => 'organization']` for a personal or service account key that works across workspaces. `workspaceId()` reads it, so it gives the Default Workspace's real ID too, and `null` for a key scoped to the organization. A `workspace_id` filter never returns an organization-scoped key.

Under the default API version, `2023-06-01`, a key also has a top-level `workspace_id`, which is `null` for a key in the Default Workspace. Version `2026-10-21` drops it. `$key['workspace_id']` and `toArray()` still have it when the API sends it, but no typed field reads it, so code that uses `workspaceId()` works the same under both versions. To read keys under the newer version:

```php
$page = $admin->withOptions(['api_version' => '2026-10-21'])->organization()->apiKeys()->list();
```

Or set it for every request with the factory's `withApiVersion('2026-10-21')`. That version changes the Messages API as well (it refuses `temperature`, `top_p` and `top_k`), which is one more reason to keep the admin client separate. See [API version](../reference/configuration.md#api-version).

## Rate limits

```php
$limits = $admin->organization()->rateLimits()->list();

foreach ($limits->data as $entry) {
    $entry->group->type;        // 'model_group', 'batch', 'token_count', 'files', 'skills' or 'web_search'
    $entry->group->displayName; // 'Claude Opus 5.5', null for any other group type
    $entry->models;             // ['claude-opus-5-5'], null for any other group type

    foreach ($entry->limits as $limit) {
        $limit->type;  // 'requests_per_minute'
        $limit->value; // 4000
    }
}
```

Each entry covers one group: a family of models, or an API surface such as the Message Batches API or the web search tool. Pass `model` (a name or an alias) to get only the entry that holds it, which is a 404 when the model has no limits, or `group_type` to keep one kind of group. Without `limit`, every entry comes back in one page.

`2023-06-01` also sends `group_type` beside `group`, and `2026-10-21` drops it. Read `$entry->group->type`, which both versions send; `$entry['group_type']` is there only when the API sent it.

## Workspaces

```php
$workspace = $admin->organization()->workspaces()->create(['name' => 'Production']);

$workspace->id;            // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
$workspace->name;          // 'Production'
$workspace->displayColor;  // '#6C5BB9'
$workspace->tags;          // ['env' => 'prod', 'team' => 'platform'], [] when it has none
$workspace->archivedAt;    // null until it's archived
$workspace->externalKeyId; // 'ekey_01SDCCSbTxrXDpWc1phhtcfK', null without a customer-managed key
$workspace->userProfileId; // 'uprof_01SDCCSbTxrXDpWc1phhtcfK', null without a user profile
```

`create()` also takes `display_color` (a hex color such as `#6C5BB9`), `tags` (string pairs whose keys can't start with `anthropic`), `data_residency`, `external_key_id` and `user_profile_id`. A workspace with a user profile refuses every inference request that doesn't name that profile. Once attached, the encryption key and the user profile can't be replaced or removed. `update()` takes the same fields:

```php
$workspace = $admin->organization()->workspaces()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'name' => 'Production EU',
    'tags' => ['env' => 'prod', 'team' => 'platform'],
]);
```

An organization has at most 100 workspaces by default, archived ones not counted; ask your account team for more. An empty `tags` (or `data_residency`) goes out as `{}`, the object the API takes for a map, never as a JSON list.

`list()` leaves out archived workspaces unless you pass `include_archived`, and the Default Workspace unless you pass `include_default`. The Default Workspace has a `wrkspc_` ID like any other, and `retrieve()` returns it with the name `Default`. It can't be renamed or archived.

```php
$page = $admin->organization()->workspaces()->list(['limit' => 10, 'include_default' => true]);
```

A boolean filter goes out as `include_default=true`, the way the official SDKs send it.

### Archiving a workspace

```php
$workspace = $admin->organization()->workspaces()->archive('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

$workspace->archivedAt; // '2024-11-01T23:59:27.427722Z'
```

Archiving can't be undone. Every API key created for the workspace is archived within seconds, and keys that aren't scoped to a workspace can no longer act in it. If you archive the Claude Code workspace, your members can no longer sign in to Claude Code through Console billing.

### Data residency

`dataResidency` says where a workspace stores its data and where its requests may run:

```php
$residency = $workspace->dataResidency; // null only in a payload from before the field was sent

$residency->workspaceGeo;         // 'us', fixed when the workspace is created
$residency->allowedInferenceGeos; // 'unrestricted', or a list such as ['us']
$residency->defaultInferenceGeo;  // 'global', for a request that names no geo
```

`allowedInferenceGeos` is the string `'unrestricted'` when every geo is allowed and an array otherwise, so compare it with `'unrestricted'` before you loop over it. You can narrow it when you create the workspace or later:

```php
$admin->organization()->workspaces()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'data_residency' => [
        'allowed_inference_geos' => ['us'],
        'default_inference_geo' => 'us',
    ],
]);
```

The default geo has to be one of the allowed ones, unless they're `unrestricted`. A workspace created without `data_residency` stores its data in `us`, allows every geo and defaults to `global`. `workspace_geo` can only be set on `create()`.

### Workspace members

Each call takes the workspace's ID first, then the member's user ID, in the order of the URL path:

```php
$members = $admin->organization()->workspaces()->members();

$member = $members->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu',
    'workspace_role' => 'workspace_developer',
]);

$member->userId;        // 'user_01WxYzAbCdEfGhJkMnPqRsTu'
$member->workspaceRole; // 'workspace_developer'

$page = $members->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 10]);

$members->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu', ['workspace_role' => 'workspace_admin']);

$removed = $members->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'user_01WxYzAbCdEfGhJkMnPqRsTu');
$removed->type; // 'workspace_member_deleted'
```

`retrieve()` takes the same two IDs. The user has to be a member of the organization already, and `remove()` takes them out of the workspace only.

The workspace roles are `workspace_user` (the Console's playground only), `workspace_restricted_developer` and `workspace_developer` (API keys and the API; the restricted role can do less in the Console), and `workspace_admin` (the workspace's settings and members). `workspace_billing` can't be given: it comes with the organization's billing role. Organization admins get `workspace_admin` in every workspace and billing members get `workspace_billing`, and while they hold those organization roles they can't be removed from a workspace or given another workspace role, except that a billing member can be raised to `workspace_admin`. The Default Workspace has no members of its own: access to it follows each member's organization role.

### Workspace rate limits

A workspace can override the organization's limits, group by group:

```php
$limits = $admin->organization()->workspaces()->rateLimits()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');

foreach ($limits->data as $entry) {
    $entry->rateLimitId;        // 'rlt_01NwFawrTvAijwqn8AjKVBPS'
    $entry->group->displayName; // 'Claude Opus 5.5'

    foreach ($entry->limits as $limit) {
        $limit->type;         // 'requests_per_minute'
        $limit->value;        // 1000, what the workspace gets
        $limit->orgLimit;     // 4000, the organization's value, null when it sets none
        $limit->source->type; // 'workspace' for an override, 'organization' for an inherited value
    }
}
```

By default the list holds overrides only. A group missing from `data`, or a limiter missing from an entry's `limits`, gets the organization's value, not unlimited. Pass `include_inherited` to see everything the workspace gets in one call: every group it can use that has organization limits, with each value marked by `source`. An inherited value equals `orgLimit`.

```php
$limits = $admin->organization()->workspaces()->rateLimits()->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'include_inherited' => true,
]);
```

`group_type` keeps one kind of group, as on the organization's list, but there's no `model` filter here. As there, `2023-06-01` also sends `group_type` on each entry, so read `$entry->group->type`.

`update()` sets or clears the overrides of one group. It takes the entry's `rateLimitId` (or the `id` of the organization's entry for the same group) and the limiters to change. An integer sets an override, `null` clears it so the organization's value applies again, and limiters you leave out keep their values:

```php
$entry = $admin->organization()->workspaces()->rateLimits()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'rlt_01NwFawrTvAijwqn8AjKVBPS', [
    'limits' => [
        ['type' => 'requests_per_minute', 'value' => 2000],
        ['type' => 'input_tokens_per_minute', 'value' => null],
    ],
]);

$entry->limits; // the overrides left on the group: requests_per_minute at 2000
```

Changes take effect within about an hour. A value above the organization's limit is stored, but the lower of the two is enforced. A `model_group` takes every limiter type except `tool_uses_per_second`, `web_search` takes only that one, and `batch` takes only `requests_per_minute`. A type the list shows but you can't set, such as `enqueued_batch_requests`, is a 400. To find the ID of a group the workspace doesn't override yet, list with `include_inherited`.

## Every page with iterate()

`list()` returns one page. For members, invites, keys, workspaces and workspace members, `limit` sets its size (1 to 1000, 20 by default), `hasMore` says whether another page follows, and `after_id` or `before_id` take a page's `lastId` or `firstId`. Rate limits, the organization's and a workspace's, page with `nextPage`, which the next call takes as `page`.

`iterate()` takes the same filters, follows the cursor for you and yields one item at a time. It requests the next page only when your loop gets there:

```php
foreach ($admin->organization()->users()->iterate(['roles' => ['developer']]) as $user) {
    // ...
}

foreach ($admin->organization()->workspaces()->members()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ') as $member) {
    // ...
}
```

## Testing

Under `ClientFake`, `retrieve()` is recorded under `Anthropic\Resources\Organization`, and each part's calls under its own class: `Anthropic\Resources\Organization\Users`, `Invites`, `ApiKeys`, `RateLimits`, `Workspaces`, `WorkspaceMembers` and `WorkspaceRateLimits`. The fakes answer with the reference's examples:

```php
use Anthropic\Resources\Organization\Users;
use Anthropic\Responses\Organization\UserListResponse;
use Anthropic\Testing\ClientFake;

$client = new ClientFake([
    UserListResponse::fake(['data' => [['role' => 'developer']]]),
]);

$client->organization()->users()->list()->data[0]->role; // 'developer'

$client->assertSent(Users::class, fn (string $method) => $method === 'list');
```

A workspace member's or rate limit's call is recorded with the workspace's ID as its first argument:

```php
use Anthropic\Resources\Organization\WorkspaceMembers;

$client->assertSent(WorkspaceMembers::class, fn (string $method, string $workspaceId) => $method === 'add' && $workspaceId === 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
```

---

For the full API reference, see the [Admin API guide](https://platform.claude.com/docs/en/manage-claude/admin-api), the [Workspaces guide](https://platform.claude.com/docs/en/manage-claude/workspaces), the [Rate Limits API guide](https://platform.claude.com/docs/en/manage-claude/rate-limits-api) and the [organization endpoint reference](https://platform.claude.com/docs/en/api/organization) on the Anthropic docs.
