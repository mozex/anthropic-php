---
title: Admin API
weight: 12
---

The Admin API manages your organization: its members, invites, API keys and rate limits. `$client->organization()` reaches it, with the names the official SDKs use (`users()`, `invites()`, `apiKeys()`, `rateLimits()`).

It takes an Admin API key, which starts with `sk-ant-admin`. Only a member with the admin role can create one, in the Console. It goes out in the `x-api-key` header like any other key, so build a client with it and keep that client for admin work:

```php
$admin = Anthropic::client($adminKey); // 'sk-ant-admin...'

$organization = $admin->organization()->retrieve();

$organization->id;   // '12345678-1234-5678-1234-567812345678'
$organization->name; // 'Organization Name'
```

An OAuth token with the `org:admin` scope works too, through `withAuthToken()` (see [Configuration](../reference/configuration.md#auth-token)), and so does a personal or service account key that isn't scoped to one workspace. Individual accounts have no Admin API: it needs an organization. A Claude Enterprise organization calls it with a scoped key created in claude.ai, and can use only the members and invites endpoints here. Claude Platform on AWS serves none of this page's endpoints.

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

## Every page with iterate()

`list()` returns one page. For members, invites and keys, `limit` sets its size (1 to 1000, 20 by default), `hasMore` says whether another page follows, and `after_id` or `before_id` take a page's `lastId` or `firstId`. Rate limits page with `nextPage`, which the next call takes as `page`.

`iterate()` takes the same filters, follows the cursor for you and yields one item at a time. It requests the next page only when your loop gets there:

```php
foreach ($admin->organization()->users()->iterate(['roles' => ['developer']]) as $user) {
    // ...
}

foreach ($admin->organization()->apiKeys()->iterate(['status' => 'active']) as $key) {
    // ...
}
```

## Testing

Under `ClientFake`, `retrieve()` is recorded under `Anthropic\Resources\Organization`, and each part's calls under its own class: `Anthropic\Resources\Organization\Users`, `Invites`, `ApiKeys` and `RateLimits`. The fakes answer with the reference's examples:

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

---

For the full API reference, see the [Admin API guide](https://platform.claude.com/docs/en/manage-claude/admin-api), the [Rate Limits API guide](https://platform.claude.com/docs/en/manage-claude/rate-limits-api) and the [organization endpoint reference](https://platform.claude.com/docs/en/api/organization) on the Anthropic docs.
