---
title: Credentials
weight: 6
---

Besides an API key, the client authenticates with short-lived OAuth tokens: from workload identity federation, from a profile on disk (the one the `ant` CLI and the other SDKs read), or from a token provider of your own. Set them on the factory with `withCredentials()`:

```php
use Anthropic\Credentials\Credentials;

$client = Anthropic::factory()
    ->withCredentials(Credentials::workloadIdentity(
        federationRuleId: 'fdrl_...',
        organizationId: '00000000-0000-0000-0000-000000000000',
        serviceAccountId: 'svac_...',
        identityTokenFile: '/var/run/secrets/anthropic.com/token',
        workspaceId: 'wrkspc_...',
    ))
    ->make();
```

Every request then carries a token as `Authorization: Bearer` with the `oauth-2025-04-20` beta. The client keeps the token and asks for another two minutes before it expires (or halfway through its life, if that's later). If that refresh fails, it keeps using the one it has, trying again every 10 seconds, until the token's last 30 seconds. When the API answers 401, the client asks for another token and sends the request once more. If that exchange is refused (an identity token is often good for one), it keeps the token it has, and you get the API's own error.

The token lives as long as the client object. A queue worker or an Octane server keeps it across jobs and requests; under PHP-FPM, which builds a client for every request, each request exchanges again. An identity token with a `jti` claim is good for one exchange, so there every request after the first is refused until your identity provider writes a new one. To share one token across processes, [extend `TokenCache`](#sharing-a-token-between-processes); the Laravel package does this with the app's cache. A key or a token beside credentials throws when the client is built, and a [cloud platform](./platforms.md) replaces them.

## From the environment

`Anthropic::fromEnvironment()` reads `ANTHROPIC_API_KEY`, then `ANTHROPIC_AUTH_TOKEN`, as before. With neither, it takes the credentials the official SDKs find, in their order:

1. The profile `ANTHROPIC_PROFILE` names. A named profile that's missing is an error.
2. Workload identity federation, when `ANTHROPIC_FEDERATION_RULE_ID`, `ANTHROPIC_ORGANIZATION_ID` and `ANTHROPIC_IDENTITY_TOKEN_FILE` (or `ANTHROPIC_IDENTITY_TOKEN`) are set. Add `ANTHROPIC_WORKSPACE_ID` when the rule covers more than one workspace. `ANTHROPIC_SERVICE_ACCOUNT_ID` is optional, since the rule names the account; if you set it, it must be that account's ID.
3. The active profile on disk, if there is one.

`Credentials::fromEnvironment()` gives the same credentials for a factory of your own, or null when there are none.

## Workload identity federation

Your identity provider's JWT is exchanged at `POST /v1/oauth/token` for a token that acts as an Anthropic service account. Pass the identity token as a file (`identityTokenFile`, read again on every exchange, so a projected token that rotates on disk is always current), as a string (`identityToken`), or as a closure (`identityTokenProvider`). The minted token is scoped to the workspace you name, or the rule's only one; a request can't switch it with `withOptions()`.

A refused exchange throws `Anthropic\Exceptions\OAuthException`, with the status in `$statusCode` and only the error the body named in the message, never the identity token: one that a proxy echoes back is masked, and the exception carries no previous one, whose request would hold it. Every rule mismatch is the same 401 (`Authentication failed`), so check the authentication history on the Workload identity page of the Claude Console for the reason. An exchange that gets no answer (the endpoint out of reach, a timeout) throws an `OAuthException` with status 0, and the client doesn't retry it: an identity token with a `jti` claim is good for one exchange, and a request that timed out may have spent it. Try again once your identity provider has written a fresh token.

An identity token file that's empty throws a `RuntimeException` naming the file, before anything is sent.

The exchange goes through an HTTP client of its own, never the one your requests use, so your middleware, logger and tracing never see the identity token or the minted one. Pass `httpClient:` to choose it.

## Profiles

A profile is a pair of JSON files in the configuration directory: `configs/<name>.json` (its `authentication` block, `organization_id`, `workspace_id` and `base_url`) and `credentials/<name>.json` (the tokens a login keeps). The directory is `ANTHROPIC_CONFIG_DIR`, else `%APPDATA%\Anthropic` on Windows, else `~/.config/anthropic`. The active profile is the one `ANTHROPIC_PROFILE` names, else the one in `active_config`, else `default`.

```php
Credentials::fromProfile('production');            // configs/production.json
Credentials::fromProfile();                          // the active profile, or null
Credentials::fromProfile('staging', '/etc/anthropic'); // another configuration directory
```

An `oidc_federation` profile runs the exchange above; its `identity_token` reads from a `file`, a `literal` or an `env` variable, and without one it takes `ANTHROPIC_IDENTITY_TOKEN_FILE` or `ANTHROPIC_IDENTITY_TOKEN`. A `user_oauth` profile uses the token an interactive login stored: with a `client_id`, the client refreshes it with the refresh token and writes both back to the credentials file; without one, it reads the file another process keeps current. A profile's `base_url` is the client's when you set none, and a login profile's `workspace_id` goes on every request unless you set your own.

The environment fills what a profile leaves out (its organization, workspace, rule, service account and identity token) and never overrides what it sets.

A login is refreshed only when the credentials file can be written or replaced (one mounted read-only on its own can't be). Each refresh can replace the refresh token, so on a read-only mount the first one would use up the token in the file and lose its replacement. The client throws instead, once the stored access token is about to expire.

On Linux and macOS the client checks who else can touch a profile's files, as the official SDKs do, and throws an `Anthropic\Exceptions\UnsafeFileException` that says how to fix it. A config file (`active_config` too) can't be writable by its group or by others, since its `base_url` decides where your tokens go; a credentials file has to be `chmod 600`. Both have to belong to the user PHP runs as, or to root.

On Windows, Anthropic's guide installs `ant` inside WSL. That login is in WSL's home directory, where PHP running on Windows doesn't look, so run your code inside WSL too.

## A token provider of your own

```php
use Anthropic\Contracts\TokenProviderContract;
use Anthropic\ValueObjects\AccessToken;

class VaultToken implements TokenProviderContract
{
    public function fetchToken(): AccessToken
    {
        // however your app gets one
        return new AccessToken($token, expiresAt: $expiresAt);
    }
}

Anthropic::factory()->withCredentials(Credentials::token(new VaultToken))->make();
```

## Sharing a token between processes

`TokenCache` holds the token in the client object and decides when to ask for another. A subclass can keep it where every process finds it, such as APCu or Redis, by overriding `kept()`, `keep()` and `invalidate()`, while the schedule above stays the same:

```php
use Anthropic\Credentials\TokenCache;
use Anthropic\Credentials\WorkloadIdentity;
use Anthropic\ValueObjects\AccessToken;

class SharedToken extends TokenCache
{
    protected function kept(): ?array
    {
        $stored = apcu_fetch('anthropic-token');

        return is_array($stored) ? [new AccessToken($stored['token'], $stored['expires_at']), $stored['fetched_at']] : null;
    }

    protected function keep(AccessToken $token, int $fetchedAt): void
    {
        apcu_store('anthropic-token', ['token' => $token->token(), 'expires_at' => $token->expiresAt, 'fetched_at' => $fetchedAt]);
    }

    public function invalidate(): void
    {
        apcu_delete('anthropic-token');
    }
}

$credentials = Credentials::token(new SharedToken(new WorkloadIdentity(
    federationRuleId: 'fdrl_...',
    organizationId: '00000000-0000-0000-0000-000000000000',
    serviceAccountId: 'svac_...',
    identityTokenFile: '/var/run/secrets/anthropic.com/token',
)));
```

When many processes can reach the refresh point at once, override `refresh()` too and let one exchange at a time behind a lock, since an identity token with a `jti` claim is good for one exchange. After a 401, `refresh(?AccessToken $refused = null)` gets the token the API refused, so don't give that one back from your store.

---

For the token exchange, the profile files and the federation rules, see Anthropic's [workload identity federation guide](https://platform.claude.com/docs/en/manage-claude/workload-identity-federation) and [reference](https://platform.claude.com/docs/en/manage-claude/wif-reference).
