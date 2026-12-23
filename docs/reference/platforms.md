---
title: Cloud Platforms
weight: 5
---

Claude also runs on Microsoft Foundry, Claude Platform on AWS, Amazon Bedrock and Google Cloud. A platform is a setting on the factory: `withPlatform()` points the client at the platform's API root and authenticates every request its way. The client and every resource work as they do against Anthropic's API, as far as the platform serves them.

```php
use Anthropic\Platforms\Foundry;

$client = Anthropic::factory()
    ->withPlatform(Foundry::fromEnvironment())
    ->make();

$response = $client->messages()->create([
    'model' => 'claude-sonnet-5-6', // your deployment's name
    'max_tokens' => 1024,
    'messages' => [['role' => 'user', 'content' => 'Hello, Claude']],
]);
```

The platform's URL, credential and workspace replace the factory's base URI, API key, auth token and workspace, wherever you set them, along with any `x-api-key`, `Authorization` or `anthropic-workspace-id` header you added, and each platform takes the credential header it doesn't use off every request (one in `withOptions()`'s `headers` too), so the Anthropic key you set there never reaches the platform's host. Two things do go out as you give them: a request's own header for the credential the platform does use (`x-api-key` on Foundry with a key, say), which replaces the platform's for that request, and the default headers of an HTTP client you bring. Everything else on the factory still applies: headers, timeouts, retries, middleware (a platform's own request step runs after yours, on the request as it's sent).

| Platform | Class | Credential |
|----------|-------|------------|
| Microsoft Foundry | `Foundry` | Azure API key, Entra ID token or token provider |
| Claude Platform on AWS | `Aws` | API key or AWS credentials |
| Claude in Amazon Bedrock | `BedrockMantle` | Bedrock bearer token or AWS credentials |
| Claude on Amazon Bedrock (`InvokeModel`) | `Bedrock` | Bedrock bearer token or AWS credentials |
| Google Cloud (Anthropic managed) | `GoogleCloud` | Google access token |
| Google Cloud (Google managed) | `Vertex` | Google access token |

## Microsoft Foundry

```php
use Anthropic\Platforms\Foundry;

new Foundry(apiKey: $azureKey, resource: 'example-resource');
new Foundry(tokenProvider: fn () => $entraTokens->current(), baseUrl: 'https://example-resource.services.ai.azure.com/anthropic');
Foundry::fromEnvironment(); // ANTHROPIC_FOUNDRY_API_KEY, ANTHROPIC_FOUNDRY_RESOURCE or ANTHROPIC_FOUNDRY_BASE_URL
```

Pass one credential: the resource's Azure API key (sent as `x-api-key`), a Microsoft Entra ID token (`Authorization: Bearer`), or a `tokenProvider` closure the client calls for a token on every request. Entra ID tokens typically expire after an hour, so a fixed `authToken` suits a short script, and a long-running process wants the provider (keep the token cached in it, since it runs on every attempt). Then pass the resource's name (`example-resource`, never its URL) or the full base URL, not both; a base URL ending in `/v1` or `/v1/messages` is trimmed back to the root. On every platform, a base URL with a query or a fragment throws.

A request's `model` is the deployment's name. Foundry has no Models API, Message Batches, Admin API or user profile endpoints, so `models()`, `batches()`, `organization()` and `userProfiles()` calls fail there, as [Managed Agents](../usage/managed-agents.md) do; create profiles with a client of the Claude API. A deployment hosted on Azure, rather than on Anthropic, refuses Skills and Files too, with a `400`. Responses carry Azure's `apim-request-id` beside Anthropic's `request-id`: Microsoft's support asks for both, so log `$response->meta()->custom->headers['apim-request-id']` with `requestId`.

## Signing with AWS credentials

The three AWS platforms take a key or token, or sign each request with AWS credentials (Signature Version 4) when you pass none. Signing goes through the [AWS SDK for PHP](https://github.com/aws/aws-sdk-php), which you install yourself: `composer require aws/aws-sdk-php`. Without it, a key still works, and a platform built to sign throws, asking for the package.

```php
use Anthropic\Platforms\BedrockMantle;

new BedrockMantle(region: 'us-east-1', awsAccessKey: $accessKeyId, awsSecretAccessKey: $secretAccessKey, awsSessionToken: $sessionToken);
new BedrockMantle(region: 'us-east-1', awsProfile: 'my-profile'); // an SSO profile, or one in ~/.aws/credentials
new BedrockMantle(region: 'us-east-1'); // the SDK's default chain: AWS_ACCESS_KEY_ID, the config files, an instance or container role
```

Signing needs the region, even beside a base URL of your own. InvokeModel's `Bedrock` finds one without you: `AWS_REGION`, else the region AWS's config file gives the profile it signs with (or the active profile when it signs with none), else `us-east-1`, the official SDK's default. Every attempt is signed again as it's sent, after any change the platform makes to the request, and the trace context headers (`traceparent`, `tracestate`, `baggage`) are left out of the signature, so a proxy that rewrites them doesn't break it.

## Claude Platform on AWS

```php
use Anthropic\Platforms\Aws;

new Aws(apiKey: $awsKey, workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2');
Aws::fromEnvironment(); // ANTHROPIC_AWS_API_KEY, ANTHROPIC_AWS_WORKSPACE_ID, AWS_REGION (or AWS_DEFAULT_REGION), ANTHROPIC_AWS_BASE_URL
```

Requests go to `https://aws-external-anthropic.{region}.api.aws` with the API key from the AWS console as `Authorization: Bearer`, or signed for the `aws-external-anthropic` service without one. Every request names its workspace in `anthropic-workspace-id`; `withOptions(['workspace_id' => ...])` sends another for one request. The workspace is required, and so is the region, unless a `baseUrl` replaces it and an API key is given. Responses carry AWS's `x-amzn-requestid` (the ID AWS support asks for) beside Anthropic's `request-id`, which `requestId` reads first; the AWS one stays in `$response->meta()->custom`.

The gateway serves no user profile action URLs, so `createActionUrl()` throws before anything is sent. `$client->userProfiles()->createEnrollmentUrl($id)` gives the customer's enrollment link there.

[Managed Agents](../usage/managed-agents.md) work there with [a few differences](https://platform.claude.com/docs/en/build-with-claude/claude-platform-on-aws#claude-managed-agents): a session that has run for 6 hours without a message from you stops until you send one, and a session in a self-hosted environment can't have a memory store.

## Claude in Amazon Bedrock

```php
use Anthropic\Platforms\BedrockMantle;

new BedrockMantle(apiKey: $bearerToken, region: 'us-east-1');
BedrockMantle::fromEnvironment(); // AWS_BEARER_TOKEN_BEDROCK (or ANTHROPIC_AWS_API_KEY), AWS_REGION, ANTHROPIC_BEDROCK_MANTLE_BASE_URL

$client->messages()->create(['model' => 'anthropic.claude-opus-5-5', ...]);
```

Bedrock's Messages API endpoint, `https://bedrock-mantle.{region}.api.aws/anthropic`, takes the same requests and streams the same events as Anthropic's API. Model IDs carry the `anthropic.` prefix. A short-term bearer token goes in `x-api-key`, as the Bedrock page says to send it; without one, requests are signed for the `bedrock-mantle` service. A [user profile](../usage/user-profiles.md#attributing-requests) set with `withOptions()` goes in the body's `user_profile_id`, since Bedrock doesn't read the header.

## Claude on Amazon Bedrock (InvokeModel)

```php
use Anthropic\Platforms\Bedrock;

new Bedrock(apiKey: $bearerToken, region: 'us-west-2');
Bedrock::fromEnvironment(); // AWS_BEARER_TOKEN_BEDROCK, AWS_REGION or AWS_DEFAULT_REGION (else AWS's config file, else us-east-1), ANTHROPIC_BEDROCK_BASE_URL

$client->messages()->create(['model' => 'global.anthropic.claude-opus-5-6', ...]);
```

Bedrock's `InvokeModel` API, at `https://bedrock-runtime.{region}.amazonaws.com`. It has models the Messages endpoint above doesn't, such as Claude Fable 5.2. A model ID is an inference profile's: a prefix that says where AWS may route the request (`global.`, `us.`, `eu.`), then the model's own ID. Pass the profile's full ARN if you have one. The client sends Messages and token counting only; any other call throws before it's sent. The client reshapes each request as `InvokeModel` takes it: the model moves into the path, the `anthropic-beta` header into the body's `anthropic_beta`, a user profile's ID into its `user_profile_id` (not on a token count), and the body gets `anthropic_version: bedrock-2023-05-31` (or the API version you set with `withApiVersion()`). A stream's AWS event stream frames come back as the Messages API's events, so `createStreamed()`, `finalMessage()` and the rest work as usual, and a Bedrock exception mid-stream throws the matching exception (`throttlingException` a `RateLimitException`). A bearer token goes as `Authorization: Bearer`; without one, requests are signed for the `bedrock` service.

## Google Cloud (Anthropic managed)

```php
use Anthropic\Platforms\GoogleCloud;

new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn () => $accessToken);
GoogleCloud::fromEnvironment(); // ANTHROPIC_GOOGLE_CLOUD_PROJECT, _WORKSPACE_ID, _LOCATION, _BASE_URL
```

Each request carries a Google access token as `Authorization: Bearer`, never an API key. The token comes from your `tokenProvider` closure, called for every request (and every retry, so keep the token cached in it), or, without one, from the [`google/auth`](https://github.com/googleapis/google-auth-library-php) package: install it with `composer require google/auth` and the client uses your application default credentials (or the `credentials` you pass), keeping each token until five minutes before it expires. When Google can't give another one then, the client goes on with the token it has until its last 30 seconds, trying again every 10 seconds; after that, a refusal throws an `OAuthException` with Google's status. `fromEnvironment()` falls back to `GOOGLE_CLOUD_PROJECT` for the project, and with no project and no `tokenProvider` the client asks the `google/auth` credentials for theirs.

A workspace's requests go to `https://claude.googleapis.com/v1/projects/{project}/locations/{location}/workspaces/{workspace}/invoke`, and the organization's (`organizations/...`, `compliance/...`, `user_profiles`) to the project's `claudeOrganization/invoke` route, so one client reaches both. `withOptions(['workspace_id' => ...])` sends one request to another workspace's route, and without a workspace, the platform's or the request's, only the organization's routes work. The workspace is in the URL, so the `anthropic-workspace-id` header never goes out. The location defaults to `global`. A `baseUrl` of your own takes every route as it is, so a request's `workspace_id` throws there rather than going to the wrong workspace. [Managed Agents](../usage/managed-agents.md) go to the workspace's route.

## Google Cloud (Google managed)

```php
use Anthropic\Platforms\Vertex;

new Vertex(region: 'global', project: 'MY_PROJECT_ID'); // google/auth's application default credentials
new Vertex(region: 'us', project: 'MY_PROJECT_ID', tokenProvider: fn () => $accessToken);
Vertex::fromEnvironment(); // CLOUD_ML_REGION, GOOGLE_CLOUD_PROJECT (or GCLOUD_PROJECT), ANTHROPIC_VERTEX_BASE_URL

$client->messages()->create(['model' => 'claude-opus-5-6', ...]);
```

Google's Agent Platform endpoint for the region: `global` goes to `aiplatform.googleapis.com`, `us` and `eu` to their multi-region hosts, any other region to `{region}-aiplatform.googleapis.com`. A single region such as `us-east5` serves Claude Sonnet 4.6 and earlier models only, so newer ones need `global`, `us` or `eu`. The token comes as on the Anthropic managed platform above. It serves Messages and token counting only. The model moves into the path (`:rawPredict`, or `:streamRawPredict` for a stream) and the body gets `anthropic_version: vertex-2023-10-16`, or the API version you set.

## Message threads

Amazon Bedrock (its Messages endpoint and `InvokeModel`) and Google managed Vertex don't thread messages. A threaded request there gets the same `thread_unsupported_request` error the API gives, without being sent, so a thread built with `continueUnthreaded: true` goes on without one, and the tool runner, which builds its thread that way, runs as usual.

---

For what each platform serves, see Anthropic's pages on [Microsoft Foundry](https://platform.claude.com/docs/en/build-with-claude/claude-in-microsoft-foundry), [Claude Platform on AWS](https://platform.claude.com/docs/en/build-with-claude/claude-platform-on-aws), [Claude in Amazon Bedrock](https://platform.claude.com/docs/en/build-with-claude/claude-in-amazon-bedrock), [Claude on Amazon Bedrock (InvokeModel)](https://platform.claude.com/docs/en/build-with-claude/claude-on-amazon-bedrock-legacy), [Google Cloud (Anthropic managed)](https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/anthropic-managed) and [Google Cloud (Google managed)](https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/google-managed).
