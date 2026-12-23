---
title: Admin API
weight: 12
---

The Admin API manages your organization: its members, workspaces, invites, API keys, rate limits, service accounts, workload identity federation, encryption keys and compliance settings. It also reports what the organization used and spent. `$client->organization()` reaches it, with the names the official SDKs use (`users()`, `workspaces()`, `invites()`, `apiKeys()`, `rateLimits()`, `serviceAccounts()`, `federation()`, `externalKeys()`, `complianceSettings()`, `usageReport()`, `costReport()`, `analytics()`).

It takes an Admin API key, which starts with `sk-ant-admin`. Only a member with the admin role can create one, in the Console. It goes out in the `x-api-key` header like any other key, so build a client with it and keep that client for admin work:

```php
$admin = Anthropic::client($adminKey); // 'sk-ant-admin...'

$organization = $admin->organization()->retrieve();

$organization->id;   // '12345678-1234-5678-1234-567812345678'
$organization->name; // 'Organization Name'
```

An OAuth token with the `org:admin` scope works too, through `withAuthToken()` (see [Configuration](../reference/configuration.md#auth-token)), and so does a personal or service account key that isn't scoped to one workspace. The service account and federation calls take only that `org:admin` token (see [Service accounts](#service-accounts) and [Workload identity federation](#workload-identity-federation)). Individual accounts have no Admin API: it needs an organization. A Claude Enterprise organization calls it with a scoped key created in claude.ai, and can use only `retrieve()` and the members and invites endpoints here, plus the usage and cost analytics with a key that has the `read:analytics` scope.

Two cloud platforms serve part of it, with their own credentials instead of an Admin API key (see [Platforms](../reference/platforms.md)). Both have the workspace calls (`create()`, `list()`, `retrieve()`, `update()` and `archive()`), the external key calls but `validate()`, and the usage and cost analytics. Claude Platform on AWS adds the [compliance settings](#compliance-settings). Google Cloud (Anthropic managed) adds the calls that read rate limits, the organization's and a workspace's, and `usageReport()->retrieveMessages()`. Nothing else on this page works there.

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

`roles` (`['developer', 'billing']`) keeps those whose role is in the list, and `email` looks someone up. That match ignores case and takes variants of an address, so `jane@example.com` also finds `jane+ops@example.com`: compare `$user->email` with the address you meant before you change or remove anyone. A filter that's `null` or an empty list isn't sent, and the list then holds every member. The same goes for every list on this page. Give `roles` a list even for one role: the API ignores `'roles' => 'billing'` and answers with everyone.

To change a member's role or remove them:

```php
$user = $admin->organization()->users()->retrieve('user_01WxYzAbCdEfGhJkMnPqRsTu');

$user = $admin->organization()->users()->update('user_01WxYzAbCdEfGhJkMnPqRsTu', ['role' => 'developer']);

$removed = $admin->organization()->users()->remove('user_01WxYzAbCdEfGhJkMnPqRsTu');
$removed->type;   // 'user_deleted'
$removed->userId; // 'user_01WxYzAbCdEfGhJkMnPqRsTu'
```

A Console organization takes `user`, `developer`, `billing` or `claude_code_user` as the new role. `admin` can't be given through the API. A Claude Enterprise organization takes `user` or `managed`.

The API can't remove a member with the admin role either. A removed member's personal keys stop working. Workspace keys keep working, whoever created them, and so does an Admin API key, since those belong to the organization. Someone who hasn't accepted their invite isn't a member yet, so delete the invite instead.

If your identity provider manages membership (SCIM), removing a member here is a 400: remove them there. A 403 whose `getErrorCode()` is `api_key_requester_unconfirmed` leaves them a member, though they may be signed out with some of their API keys off. It's safe to send the same call again.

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
$key->principal?->type; // 'user_actor' or 'service_account_actor', null for a workspace or Admin API key
$key->scope?->type;     // 'workspace' or 'organization'
$key->workspaceId();    // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
$key->keyType;          // 'user', 'service_account', 'legacy_workspace' or 'legacy_admin'
```

The list also filters by `created_by_user_id`, `key_types` and `principal_ids`, the user or service account a key acts as (an empty string finds the keys that act as neither). It leaves out Admin API keys, the one you're calling with included, unless `key_types` asks for `legacy_admin`, which an Admin API key itself isn't allowed to do (a 403). You can rename a key or change its status, but the API has no call to create one:

```php
$key = $admin->organization()->apiKeys()->update('apikey_01Rj2N8SVvo6BePZj99NhmiT', [
    'status' => 'inactive',
    'name' => 'New Key Name',
]);
```

### The key's workspace

`scope` says where a key belongs: `['type' => 'workspace', 'workspace_id' => ...]` for a key bound to one workspace, or `['type' => 'organization']` for an Admin API key, and for a personal or service account key that works across workspaces. `workspaceId()` reads it, so it gives the Default Workspace's real ID too, and `null` for a key scoped to the organization. A `workspace_id` filter never returns an organization-scoped key.

Under the default API version, `2023-06-01`, a key also has a top-level `workspace_id`, which is `null` for a key in the Default Workspace. Version `2026-10-21` drops it. `$key['workspace_id']` and `toArray()` still have it when the API sends it, but no typed field reads it, so code that uses `workspaceId()` works the same under both versions. To read keys under the newer version:

```php
$page = $admin->withOptions(['api_version' => '2026-10-21'])->organization()->apiKeys()->list();
```

Or set it for every request with the factory's `withApiVersion('2026-10-21')`. That version changes the Messages API as well (it refuses `temperature`, `top_p` and `top_k`), which is one more reason to keep the admin client separate. See [API version](../reference/configuration.md#api-version).

## Rate limits

```php
$limits = $admin->organization()->rateLimits()->list();

foreach ($limits->data as $entry) {
    $entry->group->type;        // 'model_group', 'batch' or 'web_search'
    $entry->group->displayName; // 'Claude Opus 5.5', null for any other group type
    $entry->models;             // ['claude-opus-5-5'], null for any other group type

    foreach ($entry->limits as $limit) {
        $limit->type;  // 'requests_per_minute'
        $limit->value; // 4000
    }
}
```

Each entry covers one group: a family of models, or an API surface such as the Message Batches API or the web search tool. Pass `model` (a name or an alias) to get only the entry that holds it, which is a 404 when the model has no limits, or `group_type` to keep one kind of group. The API also names the group types `token_count`, `files` and `skills`, but lists no limits for them, so filtering by one gives an empty list. Without `limit`, every entry comes back in one page.

A `model_group` can list `input_tokens_per_minute_cache_aware`, which leaves cache reads out, in place of `input_tokens_per_minute`. If your organization has fast mode limits, it also lists `fast_itpmca` and `fast_otpm`, for fast mode's input and output tokens.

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

An organization has at most 1,000 workspaces by default, not counting the Default Workspace and archived ones; ask your account team for more. An empty `tags` (or `data_residency`) goes out as `{}`, the object the API takes for a map, never as a JSON list.

Think before you repeat a `create()`: nothing ties the second call to the first, so you can end up with two workspaces. A 503 with the error code `workspace_created_incomplete` means the workspace exists, but some of what you asked for may not have taken effect. The client never retries that one, whatever `withMaxRetries()` says, and the error holds the workspace's ID:

```php
use Anthropic\Exceptions\InternalServerException;

try {
    $workspaceId = $admin->organization()->workspaces()->create(['name' => 'Production'])->id;
} catch (InternalServerException $e) {
    if ($e->getErrorCode() !== 'workspace_created_incomplete') {
        throw $e;
    }

    $workspaceId = $e->getErrorDetails()['workspace_id'];
    $e->getErrorMessage(); // what to do with it
}
```

A create that timed out can have made its workspace too, and with retries on the client sends it again. Turn them off for this call with `withOptions(['max_retries' => 0])`, and look for the workspace before you try again: a tag of your own (`'tags' => ['team' => 'production-42']`) finds it in `iterate()`.

`list()` leaves out archived workspaces unless you pass `include_archived`, and the Default Workspace unless you pass `include_default`. The Default Workspace has a `wrkspc_` ID like any other, and `retrieve()` returns it with the name `Default`. It can't be renamed or archived. Two more filters pick workspaces out: `ids`, at most 100, and `user_profile_ids`, at most 10, which doesn't go with `before_id`.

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

### Workspace service accounts

A workspace's service accounts are the memberships [Service accounts](#service-accounts) manages from the other side, and these calls take the same `org:admin` OAuth token, never an Admin API key. Each one takes the workspace's ID first, then the service account's:

```php
$serviceAccounts = $admin->organization()->workspaces()->serviceAccounts();

$membership = $serviceAccounts->add('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'service_account_id' => 'svac_01ABCDEFabcdef0123456789XY',
    'workspace_role' => 'workspace_developer',
]);

$membership->serviceAccountId; // 'svac_01ABCDEFabcdef0123456789XY'
$membership->workspaceRole;    // 'workspace_developer'

$page = $serviceAccounts->list('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', ['limit' => 10]);

$serviceAccounts->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY', ['workspace_role' => 'workspace_admin']);

$removed = $serviceAccounts->remove('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', 'svac_01ABCDEFabcdef0123456789XY');
$removed->type; // 'service_account_workspace_member_deleted'
```

`retrieve()` takes the same two IDs. The list leaves out the implicit Default Workspace memberships and archived service accounts, while `retrieve()` on the Default Workspace returns a service account's implicit membership when it has no explicit one. Only an explicit membership can be updated, so to give a service account a role in the Default Workspace, `add()` it there. An archived workspace answers each of these calls with a 400; to see which service accounts belonged to one, list each service account's workspaces instead.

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

Changes take effect within about an hour. A value above the organization's limit is stored, but the lower of the two is enforced. A `model_group` takes `requests_per_minute`, `input_tokens_per_minute`, `input_tokens_per_minute_cache_aware`, `output_tokens_per_minute`, `tokens_per_minute` and `tokens_per_day`, plus `fast_itpmca` and `fast_otpm` if your organization has fast mode limits. `web_search` takes only `tool_uses_per_second`, and `batch` only `requests_per_minute`. A type the list shows but you can't set, such as `enqueued_batch_requests`, is a 400. To find the ID of a group the workspace doesn't override yet, list with `include_inherited`.

## Service accounts

A service account (`svac_...`) is the identity that service account keys and workload identity federation tokens act as. These calls don't take an Admin API key, for reads or writes. They need an OAuth token with the `org:admin` scope, which only a member with the admin role can get. Log in with the `ant` CLI (`ant auth login --profile admin --scope org:admin`) and pass its access token to `withAuthToken()` (see [Configuration](../reference/configuration.md#auth-token)), or let a workload mint one through a federation rule that grants `org:admin`, with [`withCredentials()`](../reference/credentials.md):

```php
$admin = Anthropic::factory()
    ->withAuthToken($token) // ant auth print-credentials --profile admin --access-token
    ->make();

$serviceAccount = $admin->organization()->serviceAccounts()->create([
    'name' => 'inference-worker',
    'organization_role' => 'developer',
]);

$serviceAccount->id;               // 'svac_01SDCCSbTxrXDpWc1phhtcfK'
$serviceAccount->name;             // 'inference-worker'
$serviceAccount->organizationRole; // 'developer'
$serviceAccount->description;      // null when it has none, or '' once cleared
$serviceAccount->archivedAt;       // null until it's archived
$serviceAccount->createdByActorId; // the user_ or svac_ ID of whoever created it
```

`name` takes lowercase letters, digits and hyphens, has to be unique in the organization (a duplicate is a 409), and can't be changed later. `organization_role` is `developer` unless you send `admin`. A federation rule can grant `org:admin` only to an `admin` service account, and those rules are created in the Console. Creating an `admin` service account, or setting the role to `admin`, takes a user's token: a workload's federated token can only create `developer` ones.

```php
$page = $admin->organization()->serviceAccounts()->list(['limit' => 20]);

$serviceAccount = $admin->organization()->serviceAccounts()->update('svac_01ABCDEFabcdef0123456789XY', [
    'description' => null,
]);
```

`update()` takes `description` (`null` clears it) and `organization_role`, and refuses an archived service account. `list()` puts the newest first and leaves out archived service accounts unless you pass `include_archived`.

### Archiving a service account

```php
$serviceAccount = $admin->organization()->serviceAccounts()->archive('svac_01ABCDEFabcdef0123456789XY');

$serviceAccount->archivedAt; // '2019-12-27T18:11:19.117Z'
```

The service account's keys stop working, and it drops out of `list()`. While a live federation rule still targets it, archiving fails with a 400, so archive those rules first or point them at another service account. Archiving it again succeeds and keeps the first `archivedAt`. If the call answers a 403 whose `getErrorCode()` is `api_key_requester_unconfirmed`, the account is archived but some of its keys still work, so send it again. An archived service account can't be added to a workspace or have its role there changed, its list of workspaces comes back empty, and `retrieve()` on one of its memberships is a 404.

### A service account's workspaces

Federated tokens can act only in a workspace the service account belongs to. Every service account is an implicit `workspace_user` member of the Default Workspace; other memberships are added explicitly. `workspaces()` manages them from the service account's side, each call taking its ID first:

```php
$workspaces = $admin->organization()->serviceAccounts()->workspaces();

$membership = $workspaces->add('svac_01ABCDEFabcdef0123456789XY', [
    'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
    'workspace_role' => 'workspace_developer',
]);

$membership->workspaceId;      // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
$membership->workspaceRole;    // 'workspace_developer'
$membership->implicit;         // true only for the implicit Default Workspace membership
$membership->createdByActorId; // the user_ or svac_ ID of whoever added it

foreach ($workspaces->iterate('svac_01ABCDEFabcdef0123456789XY') as $membership) {
    // ...
}

$removed = $workspaces->remove('svac_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
$removed->type; // 'service_account_workspace_member_deleted'
```

The roles are `workspace_user`, `workspace_restricted_developer`, `workspace_developer` and `workspace_admin`. A service account can't hold `workspace_billing`. Adding a service account where it's already an explicit member replaces its role, and an archived workspace answers 400.

While a service account has no explicit Default Workspace membership, the list starts with the implicit one, so the first page can hold one entry more than `limit`. A page cursor stops working once its membership is removed, its workspace deleted or the service account archived: the next page is then a 400, and the walk has to start again from the first page.

Removing is idempotent, and it answers the same when there was nothing to remove. Removing the implicit membership changes nothing, and removing an explicit Default Workspace membership puts the implicit `workspace_user` one back. The workspace's side of the same memberships is under [Workspace service accounts](#workspace-service-accounts).

## Workload identity federation

Workload identity federation lets a workload, such as a CI job, trade the OIDC token its platform gives it for a short-lived Anthropic token, so no API key has to be stored. Two resources set it up. An issuer (`fdis_...`) registers the identity provider whose tokens you trust, and a rule (`fdrl_...`) says which of its tokens act as which service account, with which scopes and in which workspaces. `federation()` reaches both, as `issuers()` and `rules()`.

These calls take the same `org:admin` OAuth token as the [service account calls](#service-accounts), never an Admin API key, reads included. Through the API you can only create, change or archive rules whose `oauth_scope` is `workspace:developer` or `workspace:inference`, and you can't update an issuer behind a rule with any other scope (such as `org:admin`). Those take the Console, where the rule that grants a workload `org:admin` is created too.

### Federation issuers

```php
$issuers = $admin->organization()->federation()->issuers();

$issuer = $issuers->create([
    'name' => 'github-actions',
    'issuer_url' => 'https://token.actions.githubusercontent.com',
    'jwks' => ['type' => 'discovery'],
]);

$issuer->id;                      // 'fdis_01SDCCSbTxrXDpWc1phhtcfK'
$issuer->issuerUrl;               // 'https://token.actions.githubusercontent.com'
$issuer->jwks->type;              // 'discovery'
$issuer->checkJti;                // true: each token's jti is accepted once
$issuer->maxJwtLifetimeSeconds;   // 3600 unless you set it
$issuer->pollStatus?->nextPollAt; // when Anthropic fetches the keys next, null while polling is paused
```

`issuer_url` has to match the token's `iss` claim exactly. `jwks` says where Anthropic gets the signing keys:

| `jwks` | When to use |
|---|---|
| `['type' => 'discovery']` | The provider serves `/.well-known/openid-configuration` at the issuer URL. It's the default; add `discovery_base` when the document lives somewhere else. |
| `['type' => 'explicit_url', 'url' => '...']` | Point at a JWKS endpoint directly. |
| `['type' => 'inline', 'keys' => [...]]` | Upload the key set, for a provider that isn't reachable from the public internet. |

With `discovery` and no `discovery_base`, the issuer URL has to be reachable over HTTPS, since Anthropic fetches the discovery document from it. `ca_cert_pem` adds a custom CA for that fetch. `check_jti` (on by default) accepts a token's `jti` only once, and `max_jwt_lifetime_seconds` (1 to 176400, 3600 by default) caps the time between its `iat` and `exp`. A token without `iat` is refused.

```php
$page = $issuers->list(['limit' => 20]);

$issuer = $issuers->update('fdis_01ABCDEFabcdef0123456789XY', ['jwks_polling_disabled' => false]);
```

`update()` takes the same fields, and a new `jwks` replaces the old one whole. After repeated failed fetches, Anthropic pauses polling the keys and sets `jwksPollingDisabledAt`; once the endpoint works again, send `jwks_polling_disabled` as `false` to resume it (`true` is refused). An archived issuer can't be updated, so create a new one instead.

### Federation rules

```php
$rules = $admin->organization()->federation()->rules();

$rule = $rules->create([
    'name' => 'gha-deploy',
    'issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY',
    'match' => [
        'subject_prefix' => 'repo:my-org/my-repo:ref:refs/heads/main',
        'claims' => ['repository_owner' => 'my-org'],
    ],
    'target' => [
        'type' => 'service_account',
        'service_account_id' => 'svac_01ABCDEFabcdef0123456789XY',
    ],
    'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
    'oauth_scope' => 'workspace:developer',
    'token_lifetime_seconds' => 600,
]);

$rule->id;                       // 'fdrl_01SDCCSbTxrXDpWc1phhtcfK'
$rule->match->subjectPrefix;     // 'repo:my-org/my-repo:ref:refs/heads/main'
$rule->target->serviceAccountId; // 'svac_01ABCDEFabcdef0123456789XY'
$rule->oauthScope;               // 'workspace:developer'
$rule->workspaceIds;             // the workspaces it mints tokens in
$rule->appliesToAllWorkspaces;   // true when it mints in every workspace
```

`match` needs at least one of `subject_prefix` (a `*` alone doesn't count), `claims` and `condition`; `audience` alone isn't enough, and neither is an `iss` claim equal to the issuer's own URL. `subject_prefix` matches the `sub` claim exactly, unless it ends in `*`, which makes it a prefix. `claims` matches top-level string claims exactly, and `condition` is a CEL expression over `claims` for anything else. On a well-known shared issuer (GitHub Actions, GitLab, Buildkite, Terraform Cloud, Google) the rule has to pin your tenant, through an identity claim such as `repository_owner`, a subject prefix such as `repo:my-org/...`, or a condition on one of those.

Pin the subject to one exact workload. For GitHub Actions, `repo:my-org/my-repo:*` also matches pull request runs, those from forks included, so anyone who can open a pull request against the repository could mint a token through the rule.

A rule needs `workspace_id`, or `applies_to_all_workspaces` set to `true`. Its service account has to be a member of the workspace a token is minted in, which isn't checked until the exchange; every service account is a member of the Default Workspace (see [A service account's workspaces](#a-service-accounts-workspaces)). `token_lifetime_seconds` runs from 60 to 86400 (3600 by default). The rule's `attributes` field isn't supported yet: the API refuses a non-empty one, and you read it as `$rule['attributes']`, since `attributes` is the name of the array every response keeps. An empty `match`, `match.claims` or `attributes` goes out as `{}`.

```php
$page = $rules->list(['issuer_id' => 'fdis_01ABCDEFabcdef0123456789XY']);

$rule = $rules->update('fdrl_01ABCDEFabcdef0123456789XY', ['description' => null]);
```

`list()` takes `issuer_id` to keep one issuer's rules. `update()` replaces `match` and `target` whole, and `description` `null` clears it (it's stored as an empty string). The issuer can't change. On a shared issuer, a rule whose stored `match` doesn't pin the tenant needs a `match` that does in every update, even a rename.

### A rule's workspaces

`workspaces()` enables a rule in more workspaces, each call taking the rule's ID first:

```php
$workspaces = $admin->organization()->federation()->rules()->workspaces();

$enabled = $workspaces->add('fdrl_01ABCDEFabcdef0123456789XY', [
    'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
]);

$enabled->workspaceId;   // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
$enabled->workspaceName; // null here; list() fills it in

$page = $workspaces->list('fdrl_01ABCDEFabcdef0123456789XY');

$workspaces->remove('fdrl_01ABCDEFabcdef0123456789XY', 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
```

`add()` and `remove()` are both idempotent, and `add()` refuses an archived rule. `list()` returns every workspace in one answer: it takes `limit` and `page` but ignores them, and `nextPage` is always null. It shows only the workspaces enabled one by one, so read `appliesToAllWorkspaces` and the legacy `workspaceId` on the rule itself. A `workspace_id` sent to `update()` replaces a rule's single workspace, and on a rule enabled in more than one it's a 400.

### Archiving issuers and rules

```php
$rule = $rules->archive('fdrl_01ABCDEFabcdef0123456789XY');
$issuer = $issuers->archive('fdis_01ABCDEFabcdef0123456789XY');

$issuer->archivedAt; // '2019-12-27T18:11:19.117Z'
```

Archive a rule before its issuer and its service account. Archiving either one answers 400 while a live rule still references it, and a rule's issuer can't be changed, so archive the rule first or recreate it against another issuer. Archiving a rule stops its token exchange at once and empties its `workspaceId` and `workspaceIds`; tokens it already minted keep working until they expire. Archiving again succeeds and keeps the first `archivedAt`, and archived issuers and rules drop out of `list()` unless you pass `include_archived`.

## External keys

An external key registers a customer-managed encryption key (CMEK) from AWS KMS, Google Cloud KMS or Azure Key Vault, so a workspace can encrypt its data with it. CMEK has to be turned on for the organization, and an Admin API key works for these calls, as it does for most of the Admin API:

```php
$externalKey = $admin->organization()->externalKeys()->create([
    'display_name' => 'prod-us-key',
    'geo' => 'us',
    'provider_config' => [
        'type' => 'aws',
        'kms_arn' => 'arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222',
    ],
]);

$externalKey->id;                     // 'ekey_01SDCCSbTxrXDpWc1phhtcfK'
$externalKey->providerConfig->region; // 'us-east-1', read from the ARN when you don't send it
$externalKey->attachment->type;       // 'unattached' until a workspace uses it, then 'attached'
$externalKey->userProfileId;          // null unless the key is bound to a user profile
```

`provider_config` takes one of three shapes: `aws` with `kms_arn`, `gcp` with `key_name` (the Cloud KMS key's full resource name, `projects/.../cryptoKeys/...`), or `azure` with `vault_uri`, `key_name` and `tenant_id`, plus `client_id` only for a single-tenant app registration in your own directory. `$externalKey->providerConfig` has a property for each of them, null where the provider has none. `geo` takes only `us`. `user_profile_id` binds the key to a user profile for good, and a bound key attaches only to a workspace with the same profile.

`update()` changes `display_name` at any time, but `geo` and `provider_config` only while no workspace uses the key: the data it already encrypted needs the original key to decrypt. `list()` puts the newest keys first.

### Validating a key

```php
$validation = $admin->organization()->externalKeys()->validate('ekey_01SDCCSbTxrXDpWc1phhtcfK');

$validation->status; // 'success' or 'failure'
$validation->error;  // why it failed, null on success
```

Anthropic runs an encrypt and decrypt round trip against your key and waits up to 30 seconds for it, so a client built with a shorter `withTimeout()` gives up first (see [Configuration](../reference/configuration.md#timeout-configuration)). A round trip that failed or timed out still answers 200, with `status` `failure`.

### Attaching a key to a workspace

A workspace uses the key once you set its `external_key_id`, on [`create()` or `update()`](#workspaces):

```php
$workspace = $admin->organization()->workspaces()->update('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', [
    'external_key_id' => 'ekey_01SDCCSbTxrXDpWc1phhtcfK',
]);

$workspace->externalKeyId; // 'ekey_01SDCCSbTxrXDpWc1phhtcfK'
```

Attaching can't be undone, and if the key is deleted, Anthropic can't recover the data it protects. Data the workspace held before stays under Anthropic's key, so a new workspace that retains data is the place to start.

### Deleting a key

```php
$deleted = $admin->organization()->externalKeys()->delete('ekey_01SDCCSbTxrXDpWc1phhtcfK');

$deleted->type;          // 'external_key_deleted'
$deleted->externalKeyId; // 'ekey_01SDCCSbTxrXDpWc1phhtcfK'
```

Only an `unattached` key can be deleted. While any workspace uses it, archived workspaces included, the request is refused.

### On Claude Platform on AWS

Claude Platform on AWS serves every external key call but `validate()`: it validates a key when a workspace attaches it. A key's ID there is the KMS key's ARN, and the client encodes it into the path, as it does every ID, so pass it as it is. Alias ARNs are refused, and the key has to be a single-Region key in your organization's AWS account. Its [CMEK setup page](https://platform.claude.com/docs/en/manage-claude/cmek-claude-platform-on-aws) walks through the rest. Claude Enterprise sets up CMEK through its own [setup page](https://platform.claude.com/docs/en/manage-claude/cmek#set-it-up), not these calls.

## Compliance settings

```php
$settings = $admin->organization()->complianceSettings()->retrieve();

$settings->state->type; // 'enabled' or 'disabled'

$settings = $admin->organization()->complianceSettings()->update([
    'state' => ['type' => 'disabled'],
]);
```

An organization has one set of compliance settings, and `state` says whether the Compliance API is on. Turning it on starts capturing organization activity events, and `disabled` turns both off. Access Transparency events are the exception: they're captured while the Compliance API is off, and its activity feed returns them once it's on again. `update()` also takes the shorthand `['state' => 'enabled']`, and the answer always has the object form. Sending the current state changes nothing. An organization with a parent organization reads the state the parent sets. A `disabled` request is a 400 with the error code `compliance_api_in_use` when the organization has a feature that needs the Compliance API, and the message names the feature.

The reference names no credential for these two calls; an Admin API key reads the settings. The Compliance API's own data, its activity feed and audit records, takes the keys its [setup guide](https://platform.claude.com/docs/en/manage-claude/compliance-api-access) describes.

## Usage and cost

Two APIs report what your organization used and spent. The Usage and Cost Analytics API, under `analytics()`, is the current one: `usage()` lists token counts and `cost()` lists cost in USD, broken out by the dimensions you pick. The older usage and cost reports, `usageReport()->retrieveMessages()` and `costReport()->retrieve()`, still work. The Claude Code usage report sits on `usageReport()` beside them.

Claude Platform on AWS serves both analytics lists and none of the reports, and each request there covers only the workspaces in the AWS region you call, so call every region you use. Through Google Cloud (Anthropic managed), both analytics lists and the Messages usage report work with Google Cloud credentials, since the `GoogleCloud` platform sends every `organizations/` path to the organization's route (see [Platforms](../reference/platforms.md)), but the cost report doesn't.

### Usage and cost analytics

```php
$page = $admin->organization()->analytics()->usage()->list([
    'starting_at' => '2026-09-01T00:00:00Z',
    'ending_at' => '2026-09-08T00:00:00Z',
    'time_bucket_width' => '1d',
    'group_by' => ['model'],
    'limit' => 10,
]);

foreach ($page->data as $row) {
    $row->startingAt;                  // '2026-09-03T00:00:00Z'
    $row->endingAt;                    // '2026-09-04T00:00:00Z'
    $row->group->model;                // 'claude-sonnet-5'
    $row->usage->uncachedInputTokens;  // 1284500
    $row->usage->cacheReadInputTokens; // 3200000
    $row->usage->cacheCreation->ephemeral5mInputTokens; // 215300
    $row->usage->outputTokens;         // 891000
    $row->usage->totalTokens;          // 5590800
    $row->usage->serverToolUse->webSearchRequests; // 12
    $row->usage->requests;             // 4210
}

$page->dataRefreshedAt; // '2026-09-18T16:02:11Z'
```

The API is in beta, so every call goes out with the `analytics-usage-cost-2026-08-24` beta. You don't pass it: the client adds it to any betas you send, and never sends it twice. An organization with HIPAA readiness gets a 400 from both lists.

`list()` answers with the 20 largest rows unless you set `limit` (1,000 at most), so a total added up from one page can fall short. `iterate()` reads every row.

Each row is one combination of the `group_by` dimensions, up to five of them, such as `model`, `workspace_id`, `api_key_id`, `actor`, `product`, `service_tier`, `context_window`, `inference_geo` and `speed`. `$row->group` holds them all. A dimension you don't group by is `null`, and so is a grouped one on a row that has no value for it, like `model` on code execution. `product` says where the usage came from: `chat`, `claude_code`, `cowork`, `claude_meetings`, `science` (Claude Science) or `cc_security_autopatch` (work Claude Security ran), for example. A Claude Enterprise organization can also group by `claude_project_id`, read as `$row->group->claudeProjectId`, and by its tags: `tags.claude_project[cost_code]` comes back as `$row->group->tags['claude_project']['cost_code']`, and `'tags' => ['claude_project' => ['cost_code' => ['CC4410']]]` filters by it. With no `group_by` and no `time_bucket_width`, you get a single row that totals the whole range.

`time_bucket_width` (`1d`, `1h` or `1m`) splits each combination into UTC buckets, and `ending_at` is then required. `starting_at` can't be earlier than January 1, 2026 or, on the first page, more than 456 days ago by the reference (Anthropic's guide still says 365), and one request covers at most 31 days, or 24 hours with `1m` buckets. Rows come back ranked by `order_by`, largest first: `total_tokens` by default, or `output_tokens`, `uncached_input_tokens` or `requests`. For a time series, set a bucket width and `'order_by' => 'time'`. A combination with no usage has no row, so fill the gaps with zeros.

Most dimensions have a matching list filter: `models`, `workspace_ids`, `api_key_ids`, `actor_ids`, `actor_types`, `products`, `service_tiers` and more. Each takes up to 100 values, but `tags`, which takes 20 across all its keys. Values of one filter match any of them, and different filters must all match. A few belong to one kind of organization, and get a 400 elsewhere: `claude_project_ids` and `tags` are for Claude Enterprise, and `organization_ids` for a parent organization's own key, which can also group by `organization_id`. An empty string in `api_key_ids` adds the usage no API key authenticated, such as the Console's:

```php
$rows = $admin->organization()->analytics()->usage()->iterate([
    'starting_at' => '2026-09-01T00:00:00Z',
    'ending_at' => '2026-09-08T00:00:00Z',
    'workspace_ids' => ['wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'],
    'api_key_ids' => ['apikey_01Rj2N8SVvo6BePZj99NhmiT', ''],
    'group_by' => ['service_tier'],
]);

foreach ($rows as $row) {
    $row->group->serviceTier; // 'standard'
}
```

#### Who made the requests

Group by `actor` to see who used what. `$row->group->actor` is the user, service account, cloud identity or API key the usage is attributed to, or `null` when there's none:

```php
$page = $admin->organization()->analytics()->usage()->list([
    'starting_at' => '2026-09-01T00:00:00Z',
    'ending_at' => '2026-10-01T00:00:00Z',
    'group_by' => ['actor'],
    'order_by' => 'requests',
    'limit' => 25,
]);

foreach ($page->data as $row) {
    $actor = $row->group->actor;

    $actor?->type;             // 'user_actor', 'service_account_actor', 'federated_actor' or 'api_actor'
    $actor?->userId;           // 'user_01WxYzAbCdEfGhJkMnPqRsTu' for a user
    $actor?->emailAddress;     // 'user@emaildomain.com'
    $actor?->name;             // 'Jane Doe'
    $actor?->serviceAccountId; // for a service account
    $actor?->apiKeyId;         // for an API key not linked to anyone
}
```

A user who left the organization or whose account was deleted has `deleted` set to `true`, and `exclude_deleted_users` drops them. A federated identity, an AWS or Google Cloud principal, has `provider` (its `type` is `aws`, `azure`, `gcp` or `oidc`) and `subject`. Personal and service account keys act as their owner, so their usage shows the owner as the actor and the key in `api_key_id`. That's why `api_key_ids` matches every request a key authenticated, while `actor_ids` with an `apikey_` ID matches only the requests attributed to the key itself.

#### Cost

```php
$page = $admin->organization()->analytics()->cost()->list([
    'starting_at' => '2026-09-01T00:00:00Z',
    'ending_at' => '2026-10-01T00:00:00Z',
    'group_by' => ['model', 'cost_type', 'token_type'],
]);

foreach ($page->data as $row) {
    $row->group->model;     // 'claude-opus-5'
    $row->group->costType;  // 'tokens', 'web_search', 'code_execution' or 'session_usage'
    $row->group->tokenType; // 'cache_read_input_tokens', null when the cost isn't tokens
    $row->cost->amount;     // '41280.000000', after discounts and before credits
    $row->cost->listAmount; // '51600.000000', at list prices
    $row->cost->currency;   // 'USD'
    $row->cost->requests;   // null here: cost_type and token_type split a row's cost, not its requests
}
```

Amounts are in cents, with six decimal places: `'41280.000000'` is $412.80. They stay strings, never floats, so nothing is rounded on the way in. Requests a Priority Tier commitment covers show up in the usage, under `service_tier` `priority`, but add no token cost to `amount` or `listAmount` (web search on them is still billed), and the commitment's own fee isn't in this data.

The cost endpoint takes the same filters and time buckets. Its two extra dimensions, `cost_type` and `token_type`, split each row into one row per cost component or token type. They don't count toward the five dimensions or toward `limit`, so a page can hold more rows than `limit`. `order_by` takes `amount` (the default), `list_amount` or `time`.

#### Fresh data and cursors

`dataRefreshedAt` is when the data behind the page was exported. Usage after it is missing or partial, and it's `null`, with no rows, when nothing covers the range yet. Data usually refreshes within 4 hours of the usage and can take up to 24, and values can still change later. For stable totals, end your range at or before a `dataRefreshedAt` you've seen.

A cursor can expire when the data refreshes. The next page then fails with a 410, an `ErrorException` whose `getStatusCode()` is `410`, and the walk has to start again from the first page.

### The usage and cost reports

`usageReport()->retrieveMessages()` and `costReport()->retrieve()` are the legacy Usage and Cost API. Anthropic still supports it but recommends the analytics API for new code, and its [migration guide](https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api#migrate-from-usage-cost-api) maps every parameter and field across. These calls send no beta.

```php
$report = $admin->organization()->usageReport()->retrieveMessages([
    'starting_at' => '2025-08-01T00:00:00Z',
    'ending_at' => '2025-08-08T00:00:00Z',
    'group_by' => ['model'],
    'bucket_width' => '1d',
]);

foreach ($report->data as $bucket) {
    $bucket->startingAt; // '2025-08-01T00:00:00Z'
    $bucket->endingAt;   // '2025-08-02T00:00:00Z'

    foreach ($bucket->results as $result) {
        $result->model;                // 'claude-opus-5-5', null unless grouped by model
        $result->uncachedInputTokens;  // 1500
        $result->cacheReadInputTokens; // 200
        $result->cacheCreation->ephemeral1hInputTokens; // 0
        $result->outputTokens;         // 500
        $result->serverToolUse->webSearchRequests; // 10
    }
}
```

The answer is a list of time buckets, oldest first, one per `bucket_width` (`1d` by default, `1h` or `1m`). A bucket with no usage is still there, with no results, but the current minute, hour or day is left out until it ends. Usage takes about 30 minutes to show up, so the newest bucket can still be short. `limit` counts buckets: by default 7 a page for days, 24 for hours and 60 for minutes, and at most 31, 168 and 1,440. A result's dimensions are `accountId`, `apiKeyId`, `serviceAccountId`, `workspaceId`, `model`, `serviceTier`, `contextWindow`, `inferenceGeo` and `speed`, each `null` unless you group by it. `contextWindow` is a label, not a literal size: `200k-1M` means the prompt crossed its model's own long-context boundary, which can be below 200k. The filters are `models`, `workspace_ids`, `api_key_ids`, `account_ids`, `service_account_ids`, `service_tiers`, `context_window`, `inference_geos` and `speeds`. The Default Workspace's usage has a `null` `workspaceId` here, where the analytics API gives its real `wrkspc_` ID.

```php
$report = $admin->organization()->costReport()->retrieve([
    'starting_at' => '2025-01-01T00:00:00Z',
    'ending_at' => '2025-01-31T00:00:00Z',
    'group_by' => ['workspace_id', 'description'],
]);

foreach ($report->data as $bucket) {
    foreach ($bucket->results as $result) {
        $result->amount;      // '123.78912', in cents
        $result->currency;    // 'USD'
        $result->workspaceId; // 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ'
        $result->description; // 'Claude Opus 5.5 Usage - Input Tokens'
        $result->costType;    // 'tokens'
        $result->model;       // 'claude-opus-5-5'
        $result->tokenType;   // 'cache_creation.ephemeral_1h_input_tokens'
    }
}
```

The cost report comes in daily buckets only, 7 a page by default and 31 at most, with amounts as decimal strings in cents. Grouping by `description` fills `description` and the fields read from it (`costType`, `model`, `tokenType`, `serviceTier`, `contextWindow`, `inferenceGeo` and `speed`), which are `null` otherwise. Priority Tier costs aren't in it; the usage report has that usage under `service_tier` `priority`.

### Claude Code usage

```php
$report = $admin->organization()->usageReport()->retrieveClaudeCode([
    'starting_at' => '2025-09-08',
    'limit' => 20,
]);

foreach ($report->data as $record) {
    $record->actor->type;                           // 'user_actor' or 'api_actor'
    $record->actor->emailAddress;                   // 'user@emaildomain.com', for a user
    $record->actor->apiKeyName;                     // for an API key
    $record->terminalType;                          // 'iTerm.app'
    $record->isRemote;                              // false, true for a remote session such as Claude Code on the web
    $record->coreMetrics->numSessions;              // 15
    $record->coreMetrics->linesOfCode->added;       // 342
    $record->coreMetrics->commitsByClaudeCode;      // 8
    $record->coreMetrics->pullRequestsByClaudeCode; // 2
    $record->toolActions['edit_tool']->accepted;    // 25

    foreach ($record->modelBreakdown as $model) {
        $model->model;                 // 'claude-opus-5-5'
        $model->tokens->input;         // 45230
        $model->estimatedCost->amount; // 186, in cents
    }
}
```

`starting_at` is one UTC day as `YYYY-MM-DD`, and each record is one actor's activity on that day for one mix of `terminalType`, `customerType`, `subscriptionType` and `isRemote`. Someone who used two terminals has two records, so add up an actor's records for a daily total. `toolActions` is keyed by tool (`edit_tool`, `multi_edit_tool`, `write_tool`, `notebook_edit_tool`), and a tool's acceptance rate is `accepted / (accepted + rejected)`. `limit` is 20 records by default, up to 1000. Data shows up within about an hour, and only Claude Code used against your Console organization is in it: someone signed in with a Pro, Max, Team or Enterprise plan uses their claude.ai organization instead.

## Every page with iterate()

`list()` returns one page. For members, invites, keys, workspaces and workspace members, `limit` sets its size (1 to 1000, 20 by default), `hasMore` says whether another page follows, and `after_id` or `before_id` take a page's `lastId` or `firstId`. Service accounts and their workspace memberships, from either side, federation issuers and rules, and external keys page with `nextPage` instead, which the next call takes as `page`, and their `limit` runs from 1 to 100 (20 by default). A federation rule's workspaces come in one answer, so `iterate()` on them makes one request. Rate limits, the organization's and a workspace's, page with `nextPage` too, and so do the usage and cost calls.

`iterate()` takes the same filters, follows the cursor for you and yields one item at a time. It requests the next page only when your loop gets there, goes on past a page without items, and throws a `RuntimeException` if a page says more items follow but gives no way to ask for them, rather than end with some missing:

```php
foreach ($admin->organization()->users()->iterate(['roles' => ['developer']]) as $user) {
    // ...
}

foreach ($admin->organization()->workspaces()->members()->iterate('wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ') as $member) {
    // ...
}
```

For the usage and cost calls, each item is what a page's `data` holds. `iterate()` on `analytics()->usage()` and `analytics()->cost()` yields rows, `usageReport()->iterateMessages()` and `costReport()->iterate()` yield time buckets, and `usageReport()->iterateClaudeCode()` yields records.

## Testing

Under `ClientFake`, `retrieve()` is recorded under `Anthropic\Resources\Organization`, and each part's calls under its own class: `Anthropic\Resources\Organization\Users`, `Invites`, `ApiKeys`, `RateLimits`, `Workspaces`, `WorkspaceMembers`, `WorkspaceServiceAccounts`, `WorkspaceRateLimits`, `ServiceAccounts`, `ServiceAccountWorkspaces`, `FederationIssuers`, `FederationRules`, `FederationRuleWorkspaces`, `ExternalKeys`, `ComplianceSettings`, `UsageReport`, `CostReport`, `AnalyticsUsage` and `AnalyticsCost`. The fakes answer with the reference's examples:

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

Some of those examples aren't the happy path: a faked `validate()` answers `status` `failure`, the issuer, rule and service account fakes are archived, and the service account's role is `admin`. Queue your own, such as `ExternalKeyValidationResponse::fake(['status' => 'success', 'error' => null])`, when a test needs one.

A call on a workspace's members, service accounts or rate limits is recorded with the workspace's ID as its first argument, a call on a service account's workspaces with the service account's ID, and a call on a federation rule's workspaces with the rule's ID:

```php
use Anthropic\Resources\Organization\WorkspaceMembers;

$client->assertSent(WorkspaceMembers::class, fn (string $method, string $workspaceId) => $method === 'add' && $workspaceId === 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ');
```

The usage and cost fakes are each a last page, so `iterate()` on one stops after it, and `list()` answers with it:

```php
use Anthropic\Resources\Organization\AnalyticsCost;
use Anthropic\Responses\Organization\AnalyticsCostListResponse;

$client = new ClientFake([
    AnalyticsCostListResponse::fake(['data' => [['cost' => ['amount' => '1250.000000']]]]),
]);

$client->organization()->analytics()->cost()->list(['starting_at' => '2026-09-01T00:00:00Z'])->data[0]->cost->amount; // '1250.000000'

$client->assertSent(AnalyticsCost::class, fn (string $method, array $parameters) => $parameters['starting_at'] === '2026-09-01T00:00:00Z');
```

---

For the full API reference, see the [Admin API guide](https://platform.claude.com/docs/en/manage-claude/admin-api), the [Workspaces guide](https://platform.claude.com/docs/en/manage-claude/workspaces), the [guide to managing workload identity federation with the Admin API](https://platform.claude.com/docs/en/manage-claude/wif-admin-api), the [guide to adding an encryption key with the Admin API](https://platform.claude.com/docs/en/manage-claude/cmek-admin-api), the [Rate Limits API guide](https://platform.claude.com/docs/en/manage-claude/rate-limits-api), the [Usage and Cost Analytics API guide](https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api), the [Usage and Cost API guide](https://platform.claude.com/docs/en/manage-claude/usage-cost-api), the [Claude Code Analytics API guide](https://platform.claude.com/docs/en/manage-claude/claude-code-analytics-api) and the [organization endpoint reference](https://platform.claude.com/docs/en/api/organization) on the Anthropic docs.
