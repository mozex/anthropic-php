---
title: Cloud Platforms
weight: 5
---

Claude also runs on Microsoft Foundry, Claude Platform on AWS and Google Cloud. A platform is a setting on the factory: `withPlatform()` points the client at the platform's API root and authenticates every request its way. The client and every resource work as they do against Anthropic's API, as far as the platform serves them.

```php
use Anthropic\Platforms\Foundry;

$client = Anthropic::factory()
    ->withPlatform(Foundry::fromEnvironment())
    ->make();

$response = $client->messages()->create([
    'model' => 'claude-opus-5-5', // your deployment's name
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => 'Hello, Claude']],
]);
```

The platform's URL, credential and workspace replace the factory's base URI, API key, auth token and workspace, wherever you set them, along with any `x-api-key`, `Authorization` or `anthropic-workspace-id` header you added, and each platform takes the credential header it doesn't use off every request (one in `withOptions()`'s `headers` too), so an Anthropic key never reaches the platform's host. Everything else on the factory still applies: headers, timeouts, retries, middleware (a platform's own request step runs after yours, on the request as it's sent).

## Microsoft Foundry

```php
use Anthropic\Platforms\Foundry;

new Foundry(apiKey: $azureKey, resource: 'example-resource');
new Foundry(tokenProvider: fn () => $entraTokens->current(), baseUrl: 'https://example-resource.services.ai.azure.com/anthropic');
Foundry::fromEnvironment(); // ANTHROPIC_FOUNDRY_API_KEY, ANTHROPIC_FOUNDRY_RESOURCE or ANTHROPIC_FOUNDRY_BASE_URL
```

Pass one credential: the resource's Azure API key (sent as `x-api-key`), a Microsoft Entra ID token (`Authorization: Bearer`), or a `tokenProvider` closure the client calls for a token on every request. Entra ID tokens typically expire after an hour, so a fixed `authToken` suits a short script, and a long-running process wants the provider (keep the token cached in it, since it runs on every attempt). Then pass the resource name or the full base URL, not both; a base URL ending in `/v1` or `/v1/messages` is trimmed back to the root.

A request's `model` is the deployment's name. Foundry serves no Models API and no Message Batches, so `models()` and `batches()` calls fail there. Responses carry Azure's `apim-request-id` beside Anthropic's `request-id`: Microsoft's support asks for both, so log `$response->meta()->custom->headers['apim-request-id']` with `requestId`.

## Claude Platform on AWS

```php
use Anthropic\Platforms\Aws;

new Aws(apiKey: $awsKey, workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2');
Aws::fromEnvironment(); // ANTHROPIC_AWS_API_KEY, ANTHROPIC_AWS_WORKSPACE_ID, AWS_REGION (or AWS_DEFAULT_REGION), ANTHROPIC_AWS_BASE_URL
```

Requests go to `https://aws-external-anthropic.{region}.api.aws` with the API key from the AWS console as `Authorization: Bearer`. Every request names its workspace in `anthropic-workspace-id`; `withOptions(['workspace_id' => ...])` sends another for one request. The API key and the workspace are required, and so is the region, unless a `baseUrl` replaces it. Responses carry AWS's `x-amzn-requestid` (the ID AWS support asks for) beside Anthropic's `request-id`, which `requestId` reads first; the AWS one stays in `$response->meta()->custom`.

The gateway serves no user profile action URLs, so `createActionUrl()` throws before anything is sent. Create those with a client of the Claude API.

## Google Cloud (Anthropic managed)

```php
use Anthropic\Platforms\GoogleCloud;

new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn () => $accessToken);
GoogleCloud::fromEnvironment(); // ANTHROPIC_GOOGLE_CLOUD_PROJECT, _WORKSPACE_ID, _LOCATION, _BASE_URL
```

Each request carries a Google access token as `Authorization: Bearer`, never an API key. The token comes from your `tokenProvider` closure, called for every request (and every retry, so keep the token cached in it), or, without one, from the [`google/auth`](https://github.com/googleapis/google-auth-library-php) package: install it with `composer require google/auth` and the client uses your application default credentials (or the `credentials` you pass), keeping each token until five minutes before it expires. `fromEnvironment()` falls back to `GOOGLE_CLOUD_PROJECT` for the project, and with no project and no `tokenProvider` the client asks the `google/auth` credentials for theirs.

A workspace's requests go to `https://claude.googleapis.com/v1/projects/{project}/locations/{location}/workspaces/{workspace}/invoke`, and the organization's (`organizations/...`, `user_profiles`) to the project's `claudeOrganization/invoke` route, so one client reaches both. `withOptions(['workspace_id' => ...])` sends one request to another workspace's route, and without a workspace, the platform's or the request's, only the organization's routes work. The workspace is in the URL, so the `anthropic-workspace-id` header never goes out. The location defaults to `global`. A `baseUrl` of your own takes every route as it is, so a request's `workspace_id` throws there rather than going to the wrong workspace.

---

For what each platform serves, see Anthropic's pages on [Microsoft Foundry](https://platform.claude.com/docs/en/build-with-claude/claude-in-microsoft-foundry), [Claude Platform on AWS](https://platform.claude.com/docs/en/build-with-claude/claude-platform-on-aws) and [Google Cloud (Anthropic managed)](https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/anthropic-managed).
