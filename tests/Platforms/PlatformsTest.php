<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Platforms\Aws;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\BedrockMantle;
use Anthropic\Platforms\Foundry;
use Anthropic\Platforms\GoogleCloud;
use Anthropic\Platforms\Platform;
use Anthropic\Platforms\Vertex;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\ProjectIdProviderInterface;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// The resource, region, project and workspace are the platform pages' examples; the keys and tokens are composed.

test('Foundry sends to its resource with the Azure key, never a first-party credential, and reads apim-request-id', function () {
    $history = [];
    // composed: Foundry's request ID
    $client = platformClient(new Foundry(apiKey: 'azure-key', resource: 'example-resource'), $history, platformAnswer(['apim-request-id' => 'a1b2c3']));

    $response = $client->messages()->create(platformMessage());
    $request = sentRequest($history);

    expect((string) $request->getUri())->toBe('https://example-resource.services.ai.azure.com/anthropic/v1/messages')
        ->and($request->getHeaderLine('x-api-key'))->toBe('azure-key')
        ->and($request->hasHeader('Authorization'))->toBeFalse()
        ->and($request->hasHeader('anthropic-workspace-id'))->toBeFalse()
        ->and($request->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and($response->meta()->requestId)->toBe('a1b2c3');
});

test('Foundry takes an Entra ID token or a base URL, and refuses what it can\'t send', function () {
    $history = [];
    $client = platformClient(new Foundry(authToken: 'entra-token', baseUrl: 'https://example-resource.services.ai.azure.com/anthropic/v1/messages/'), $history, platformAnswer());

    $client->messages()->create(platformMessage());

    expect((string) sentRequest($history)->getUri())->toBe('https://example-resource.services.ai.azure.com/anthropic/v1/messages')
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer entra-token')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        ->and(fn () => new Foundry(apiKey: 'azure-key', authToken: 'entra-token', resource: 'example-resource'))->toThrow(InvalidArgumentException::class, 'not several')
        ->and(fn () => new Foundry(authToken: 'entra-token', resource: 'example-resource', tokenProvider: fn (): string => 'entra-token'))->toThrow(InvalidArgumentException::class, 'not several')
        ->and(fn () => new Foundry(resource: 'example-resource'))->toThrow(InvalidArgumentException::class, 'ANTHROPIC_FOUNDRY_API_KEY')
        ->and(fn () => new Foundry(apiKey: 'azure-key'))->toThrow(InvalidArgumentException::class, 'ANTHROPIC_FOUNDRY_RESOURCE')
        ->and(fn () => new Foundry(apiKey: 'azure-key', resource: 'example-resource', baseUrl: 'https://example-resource.services.ai.azure.com/anthropic'))->toThrow(InvalidArgumentException::class, 'a resource or a base URL, not both');
});

test('Foundry asks a token provider for an Entra ID token on every request, trimmed, and refuses an empty one', function () {
    $history = [];
    $tokens = ["entra-token-1\n", 'entra-token-2', ''];
    $client = platformClient(new Foundry(resource: 'example-resource', tokenProvider: function () use (&$tokens): string {
        return array_shift($tokens) ?? '';
    }), $history, platformAnswer(), platformAnswer());

    $client->messages()->create(platformMessage());
    $client->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer entra-token-1')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer entra-token-2')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        ->and(fn () => $client->messages()->create(platformMessage()))->toThrow(InvalidArgumentException::class, 'The token provider for Foundry gave no token')
        ->and($history)->toHaveCount(2);
});

test('a platform drops the custom credential and workspace headers, which would reach its host', function () {
    $history = [];
    $foundry = Anthropic::factory()
        ->withPlatform(new Foundry(apiKey: 'azure-key', resource: 'example-resource'))
        ->withHttpHeader('Authorization', 'Bearer gateway-token')
        ->withHttpHeader('X-Api-Key', 'gateway-key')
        ->withHttpHeader('Anthropic-Workspace-Id', 'wrkspc_first_party')
        ->withHttpHeader('x-trace', 'kept')
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make();

    $foundry->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('x-api-key'))->toBe('azure-key')
        ->and(sentRequest($history)->hasHeader('Authorization'))->toBeFalse()
        ->and(sentRequest($history)->hasHeader('anthropic-workspace-id'))->toBeFalse()
        ->and(sentRequest($history)->getHeaderLine('x-trace'))->toBe('kept');
});

test('a request\'s own credential header never reaches a platform that doesn\'t use it', function (Platform $platform, string $header) {
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform($platform)
        ->withHttpHeader('X-Api-Key', 'gateway-key')
        ->withHttpClient(platformHttp($history, platformAnswer(), platformAnswer()))
        ->make();

    $client->messages()->create(platformMessage());
    $client->withOptions(['headers' => [$header => 'sk-ant-first-party']])->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('x-api-key'))->not->toBe('gateway-key')
        ->and(sentRequest($history, 1)->getHeaderLine($header))->not->toContain('sk-ant-first-party');
})->with([
    'Foundry with a key, a request\'s Authorization' => [fn () => new Foundry(apiKey: 'azure-key', resource: 'example-resource'), 'Authorization'],
    'Foundry with a token, a request\'s x-api-key' => [fn () => new Foundry(authToken: 'entra-token', resource: 'example-resource'), 'x-api-key'],
    'Claude Platform on AWS, a request\'s x-api-key' => [fn () => new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2'), 'x-api-key'],
    'Claude Models on Google Cloud, a request\'s x-api-key' => [fn () => new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'), 'x-api-key'],
]);

test('a token a header can\'t carry is refused without being shown', function () {
    $history = [];
    $client = platformClient(new Foundry(resource: 'example-resource', tokenProvider: fn (): string => "secret-token\nWARNING: cached"), $history, platformAnswer());

    try {
        $client->messages()->create(platformMessage());
        $message = null;
    } catch (InvalidArgumentException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toBe('The token provider for Foundry gave a token a header can\'t carry.')
        ->and($history)->toBe([]);
});

test('Claude Platform on AWS sends to its region with the API key and the workspace, a request\'s own workspace winning', function () {
    $history = [];
    // composed: AWS's request ID beside Anthropic's
    $client = platformClient(new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2'), $history, platformAnswer(['x-amzn-requestid' => 'aws-1', 'request-id' => 'req_1']), platformAnswer(['x-amzn-requestid' => 'aws-2']));

    $first = $client->messages()->create(platformMessage());
    $second = $client->withOptions(['workspace_id' => 'wrkspc_other'])->messages()->create(platformMessage());

    expect((string) sentRequest($history)->getUri())->toBe('https://aws-external-anthropic.us-west-2.api.aws/v1/messages')
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer aws-key')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        ->and(sentRequest($history)->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_01AbCdEf23GhIj')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_other')
        ->and($first->meta()->requestId)->toBe('req_1')
        ->and($second->meta()->requestId)->toBe('aws-2');
});

test('Claude Platform on AWS refuses an action URL before sending it, without retrying, and needs its workspace, its region, and a key or a whole AWS key pair', function () {
    $history = [];
    $client = platformClient(new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2'), $history, platformAnswer());

    expect(fn () => $client->userProfiles()->createActionUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9', ['action' => ['type' => 'enroll_end_user']]))
        ->toThrow(InvalidArgumentException::class, 'Claude Platform on AWS serves no user profile action URLs: `userProfiles()->createEnrollmentUrl()` gives the customer\'s link there.')
        ->and($history)->toBe([])
        ->and(fn () => new Aws(apiKey: 'aws-key', region: 'us-west-2'))->toThrow(InvalidArgumentException::class, 'ANTHROPIC_AWS_WORKSPACE_ID')
        ->and(fn () => new Aws(workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2', awsAccessKey: 'AKIDEXAMPLE'))->toThrow(InvalidArgumentException::class, 'both an AWS access key ID and its secret access key')
        ->and(fn () => new Aws(workspaceId: 'wrkspc_01AbCdEf23GhIj', baseUrl: 'https://aws-proxy.example.com'))->toThrow(InvalidArgumentException::class, 'its region to sign with AWS credentials')
        ->and(fn () => new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj'))->toThrow(InvalidArgumentException::class, 'AWS_REGION');
});

test('Claude Models on Google Cloud routes a workspace\'s requests and the organization\'s, with a fresh token each time and no first-party header', function () {
    $history = [];
    $tokens = 0;
    $platform = new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: function () use (&$tokens): string {
        return 'google-token-'.++$tokens;
    });
    $client = platformClient($platform, $history, platformAnswer(), platformProfileList());

    $client->messages()->create(platformMessage());
    $client->userProfiles()->list(['limit' => 1]);

    expect((string) sentRequest($history)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1/messages')
        ->and((string) sentRequest($history, 1)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/claudeOrganization/invoke/v1/user_profiles?limit=1')
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer google-token-1')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer google-token-2')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        ->and(sentRequest($history)->hasHeader('anthropic-workspace-id'))->toBeFalse();
});

test('a request\'s own workspace picks its route on Google Cloud, never the organization\'s', function () {
    $history = [];
    $platform = new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token');
    $client = platformClient($platform, $history, platformAnswer(), platformProfileList());

    $client->withOptions(['workspace_id' => 'wrkspc_other'])->messages()->create(platformMessage());
    $client->withOptions(['workspace_id' => 'wrkspc_other'])->userProfiles()->list();

    $history2 = [];
    // without a workspace of the platform's, a request's own makes a workspace route go
    $organization = platformClient(new GoogleCloud(project: 'my-project-id', tokenProvider: fn (): string => 'google-token'), $history2, platformAnswer());
    $organization->withOptions(['workspace_id' => 'wrkspc_other/../x'])->messages()->create(platformMessage());

    expect((string) sentRequest($history)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/workspaces/wrkspc_other/invoke/v1/messages')
        ->and((string) sentRequest($history, 1)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/claudeOrganization/invoke/v1/user_profiles')
        ->and(sentRequest($history)->hasHeader('anthropic-workspace-id'))->toBeFalse()
        // encoded, so a workspace can't climb out of its route
        ->and((string) sentRequest($history2)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/global/workspaces/wrkspc_other%2F..%2Fx/invoke/v1/messages');
});

test('Google Cloud\'s settings show its workspace, and a base URL of your own refuses a request\'s', function () {
    $history = [];
    $routed = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'), $history);
    // composed: a proxy in front of the gateway
    $proxied = platformClient(new GoogleCloud(baseUrl: 'https://claude-proxy.example.com', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'), $history);

    expect($routed->settings()->workspaceId)->toBe('wrkspc_01AbCdEf23GhIj')
        ->and($proxied->settings()->workspaceId)->toBeNull()
        ->and(fn () => $proxied->withOptions(['workspace_id' => 'wrkspc_other'])->messages()->create(platformMessage()))->toThrow(InvalidArgumentException::class, 'a request\'s workspace can\'t pick one')
        ->and($history)->toBe([]);
});

test('the platform\'s step runs after the caller\'s middleware, and a retry asks for a fresh token', function () {
    $history = [];
    $seen = [];
    $tokens = 0;
    $http = platformHttp(
        $history,
        // composed: an overloaded answer, then the reply
        new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'),
        platformAnswer(),
        platformProfileList(),
    );
    $client = Anthropic::factory()
        ->withPlatform(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: function () use (&$tokens): string {
            return 'google-token-'.++$tokens;
        }))
        ->withMiddleware(function (RequestInterface $request, Closure $next) use (&$seen): ResponseInterface {
            $seen[] = $request;

            return $next($request);
        })
        ->withHttpClient($http)
        ->withMaxRetries(2)
        ->withRetrySleep(fn (int $milliseconds) => null)
        ->make();

    $client->messages()->create(platformMessage());
    $client->userProfiles()->list();

    expect($seen)->toHaveCount(3)
        ->and($seen[0]->hasHeader('Authorization'))->toBeFalse()
        // the caller's middleware sees the workspace's root; the organization's route is the platform's last step
        ->and($seen[2]->getUri()->getPath())->toBe('/v1/projects/my-project-id/locations/global/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1/user_profiles')
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer google-token-1')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer google-token-2')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/projects/my-project-id/locations/global/claudeOrganization/invoke/v1/user_profiles');
});

test('without a workspace only the organization\'s routes go, and a base URL of your own takes every route', function () {
    $history = [];
    $organization = platformClient(new GoogleCloud(project: 'my-project-id', location: 'us-east5', tokenProvider: fn (): string => 'google-token'), $history, platformProfileList());

    $organization->userProfiles()->list();

    expect((string) sentRequest($history)->getUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/us-east5/claudeOrganization/invoke/v1/user_profiles')
        ->and(fn () => $organization->messages()->create(platformMessage()))->toThrow(InvalidArgumentException::class, 'Pass Claude Models on Google Cloud a workspace ID');

    $history = [];
    // composed: a proxy in front of the gateway
    $proxied = platformClient(new GoogleCloud(baseUrl: 'https://claude-proxy.example.com', tokenProvider: fn (): string => 'google-token'), $history, platformAnswer());
    $proxied->messages()->create(platformMessage());

    expect((string) sentRequest($history)->getUri())->toBe('https://claude-proxy.example.com/v1/messages')
        ->and(fn () => new GoogleCloud(tokenProvider: fn (): string => 'google-token'))->toThrow(InvalidArgumentException::class, 'ANTHROPIC_GOOGLE_CLOUD_PROJECT')
        ->and(fn () => new GoogleCloud(project: 'my-project-id', tokenProvider: fn (): string => 'google-token', credentials: new stdClass))->toThrow(InvalidArgumentException::class, 'not both');
});

test('Google credentials give the token, kept until five minutes before it expires, and the project', function () {
    $credentials = new class implements FetchAuthTokenInterface, ProjectIdProviderInterface
    {
        public int $fetched = 0;

        // a token that expires within the five minutes, fetched again on the next request
        public int $expiresIn = 200;

        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            $this->fetched++;

            return ['access_token' => "adc-token-{$this->fetched}", 'expires_at' => time() + $this->expiresIn];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }

        public function getProjectId(?callable $httpHandler = null): string
        {
            return 'my-project-id';
        }
    };
    $history = [];
    $client = platformClient(new GoogleCloud(workspaceId: 'wrkspc_01AbCdEf23GhIj', credentials: $credentials), $history, platformAnswer(), platformAnswer(), platformAnswer());

    $client->messages()->create(platformMessage());
    $credentials->expiresIn = 3600;
    $client->messages()->create(platformMessage());
    $client->messages()->create(platformMessage());

    expect((string) sentRequest($history)->getUri())->toStartWith('https://claude.googleapis.com/v1/projects/my-project-id/')
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-1')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-2')
        // the second one lasts an hour, so it's kept
        ->and(sentRequest($history, 2)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-2')
        ->and($credentials->fetched)->toBe(2);
});

test('a token Google gives with expires_in only is kept until five minutes before then', function (int $expiresIn, int $fetches) {
    $credentials = new class($expiresIn) implements FetchAuthTokenInterface
    {
        public int $fetched = 0;

        public function __construct(private readonly int $expiresIn) {}

        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            $this->fetched++;

            // as a service account's or a user's refresh answers: no expires_at
            return ['access_token' => "sa-token-{$this->fetched}", 'expires_in' => $this->expiresIn, 'token_type' => 'Bearer'];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }
    };
    $history = [];
    $client = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', credentials: $credentials), $history, platformAnswer(), platformAnswer());

    $client->messages()->create(platformMessage());
    $client->messages()->create(platformMessage());

    expect($credentials->fetched)->toBe($fetches);
})->with([
    'an hour' => [3599, 1],
    'within the five minutes' => [200, 2],
]);

test('a stream comes back through every platform', function (Platform $platform) {
    $history = [];
    $client = platformClient($platform, $history, new Response(200, ['Content-Type' => 'text/event-stream'], messagesCompletionStream()));

    $stream = $client->messages()->createStreamed(platformMessage());

    expect($stream->finalMessage()->content[0]->text)->not->toBe('')
        ->and(sentRequest($history)->getHeaderLine('anthropic-version'))->toBe('2023-06-01');
})->with([
    'Foundry' => [fn () => new Foundry(apiKey: 'azure-key', resource: 'example-resource')],
    'Claude Platform on AWS' => [fn () => new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2')],
    'Claude Models on Google Cloud' => [fn () => new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token')],
]);

test('each platform reads its own environment variables', function () {
    [$foundry, $aws, $google] = withPlatformEnvironment([
        'ANTHROPIC_FOUNDRY_API_KEY' => 'azure-key',
        'ANTHROPIC_FOUNDRY_RESOURCE' => 'example-resource',
        'ANTHROPIC_AWS_API_KEY' => 'aws-key',
        'ANTHROPIC_AWS_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj',
        'AWS_REGION' => 'us-east-1',
        'AWS_DEFAULT_REGION' => 'us-west-2',
        'GOOGLE_CLOUD_PROJECT' => 'my-project-id',
        'ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj',
        'ANTHROPIC_GOOGLE_CLOUD_LOCATION' => 'us-east5',
    ], fn (): array => [Foundry::fromEnvironment(), Aws::fromEnvironment(), GoogleCloud::fromEnvironment(tokenProvider: fn (): string => 'google-token')]);

    // composed: proxies in front of each platform
    [$foundryUrl, $awsUrl, $googleUrl] = withPlatformEnvironment([
        'ANTHROPIC_FOUNDRY_API_KEY' => 'azure-key',
        'ANTHROPIC_FOUNDRY_BASE_URL' => 'https://foundry-proxy.example.com/anthropic/v1',
        'ANTHROPIC_AWS_API_KEY' => 'aws-key',
        'ANTHROPIC_AWS_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj',
        'ANTHROPIC_AWS_BASE_URL' => 'https://aws-proxy.example.com',
        'ANTHROPIC_GOOGLE_CLOUD_BASE_URL' => 'https://google-proxy.example.com',
    ], fn (): array => [Foundry::fromEnvironment(), Aws::fromEnvironment(), GoogleCloud::fromEnvironment(tokenProvider: fn (): string => 'google-token')]);

    $entra = withPlatformEnvironment([
        'ANTHROPIC_FOUNDRY_API_KEY' => 'azure-key',
        'ANTHROPIC_FOUNDRY_RESOURCE' => 'example-resource',
    ], fn (): Foundry => Foundry::fromEnvironment(tokenProvider: fn (): string => 'entra-token'));
    $history = [];
    platformClient($entra, $history, platformAnswer())->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer entra-token')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        ->and($foundry->baseUri())->toBe('https://example-resource.services.ai.azure.com/anthropic/v1')
        ->and($foundry->headers())->toBe(['x-api-key' => 'azure-key'])
        // AWS_REGION before AWS_DEFAULT_REGION
        ->and($aws->baseUri())->toBe('https://aws-external-anthropic.us-east-1.api.aws/v1')
        ->and($aws->headers())->toBe(['Authorization' => 'Bearer aws-key', 'anthropic-workspace-id' => 'wrkspc_01AbCdEf23GhIj'])
        ->and($google->baseUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/us-east5/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1')
        ->and($foundryUrl->baseUri())->toBe('https://foundry-proxy.example.com/anthropic/v1')
        ->and($awsUrl->baseUri())->toBe('https://aws-proxy.example.com/v1')
        ->and($googleUrl->baseUri())->toBe('https://google-proxy.example.com/v1');
});

test('Claude Platform on AWS makes the enrollment link the verification portal page has there', function () {
    $history = [];
    $client = platformClient(new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2'), $history, new Response(200, ['Content-Type' => 'application/json'], userProfilesDocsExamples()['enrollment URL']));

    $client->userProfiles()->createEnrollmentUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9');

    expect((string) sentRequest($history)->getUri())->toBe('https://aws-external-anthropic.us-west-2.api.aws/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9/enrollment_url')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('user-profiles-2026-08-18');
});

test('Google Cloud sends every organization route to the organization\'s URL', function (Closure $call, string $path) {
    $history = [];
    $client = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'), $history, new Response(200, ['Content-Type' => 'application/json'], '{}'));

    $call($client);

    expect((string) sentRequest($history)->getUri())->toBe("https://claude.googleapis.com/v1/projects/my-project-id/locations/global/claudeOrganization/invoke/v1/{$path}");
})->with([
    'organizations' => [fn (Client $client) => $client->request('GET', '/v1/organizations/me'), 'organizations/me'],
    'one user profile' => [fn (Client $client) => $client->request('GET', '/v1/user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9'), 'user_profiles/uprof_011CZkZCu8hGbp5mYRQgUmz9'],
    'the Compliance API' => [fn (Client $client) => $client->request('GET', '/v1/compliance/activities'), 'compliance/activities'],
]);

test('a project or location the URL has to encode still routes', function () {
    $history = [];
    // composed: a domain-scoped project ID
    $client = platformClient(new GoogleCloud(project: 'example.com:my-project', location: 'us east5', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'), $history, platformAnswer(), platformProfileList());

    $client->messages()->create(platformMessage());
    $client->userProfiles()->list();

    expect((string) sentRequest($history)->getUri())->toBe('https://claude.googleapis.com/v1/projects/example.com%3Amy-project/locations/us%20east5/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1/messages')
        ->and((string) sentRequest($history, 1)->getUri())->toBe('https://claude.googleapis.com/v1/projects/example.com%3Amy-project/locations/us%20east5/claudeOrganization/invoke/v1/user_profiles');
});

test('a resource or a region that isn\'t a name, and a base URL that ends in more than a path, are refused without being shown', function (Closure $build, string $message) {
    try {
        $build();
        $exception = null;
    } catch (InvalidArgumentException $exception) {
    }

    expect($exception?->getMessage())->toContain($message)
        ->and($exception?->getMessage())->not->toContain('example.com');
})->with([
    'a URL as Foundry\'s resource' => [fn () => new Foundry(apiKey: 'azure-key', resource: 'https://example.com'), 'Pass Foundry the name of its resource'],
    'a host as AWS\'s region' => [fn () => new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'example.com/'), 'Pass Claude Platform on AWS the name of its region'],
    'a host as Claude in Amazon Bedrock\'s region' => [fn () => new BedrockMantle(apiKey: 'bedrock-token', region: 'example.com/'), 'Pass Claude in Amazon Bedrock the name of its region'],
    'a host as Bedrock\'s region' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'example.com/'), 'Pass Claude on Amazon Bedrock the name of its region'],
    'a host as Vertex\'s region' => [fn () => new Vertex(region: 'example.com/', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'), 'Pass Claude Models on Google Cloud (Google managed) the name of its region'],
    'Foundry\'s base URL' => [fn () => new Foundry(apiKey: 'azure-key', baseUrl: 'https://proxy.example.com/anthropic?code=secret'), 'Pass Foundry a base URL without a query or a fragment'],
    'AWS\'s base URL' => [fn () => new Aws(apiKey: 'aws-key', workspaceId: 'wrkspc_01AbCdEf23GhIj', baseUrl: 'https://proxy.example.com?code=secret'), 'Pass Claude Platform on AWS a base URL without'],
    'Claude in Amazon Bedrock\'s base URL' => [fn () => new BedrockMantle(apiKey: 'bedrock-token', baseUrl: 'https://proxy.example.com#top'), 'Pass Claude in Amazon Bedrock a base URL without'],
    'Bedrock\'s base URL' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2', baseUrl: 'https://proxy.example.com?code=secret'), 'Pass Claude on Amazon Bedrock a base URL without'],
    'Google Cloud\'s base URL' => [fn () => new GoogleCloud(baseUrl: 'https://proxy.example.com?code=secret', tokenProvider: fn (): string => 'google-token'), 'Pass Claude Models on Google Cloud a base URL without'],
    'Vertex\'s base URL' => [fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', baseUrl: 'https://proxy.example.com/v1?code=secret', tokenProvider: fn (): string => 'google-token'), 'Pass Claude Models on Google Cloud (Google managed) a base URL without'],
]);

test('a blank argument reads as not given, so its environment variable is taken', function () {
    $google = fn (): string => 'google-token';
    [$foundry, $aws, $mantle, $bedrock, $cloud, $vertex] = withPlatformEnvironment([
        'ANTHROPIC_FOUNDRY_API_KEY' => 'azure-key',
        'ANTHROPIC_FOUNDRY_RESOURCE' => 'example-resource',
        'ANTHROPIC_AWS_API_KEY' => 'aws-key',
        'ANTHROPIC_AWS_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj',
        'AWS_BEARER_TOKEN_BEDROCK' => 'bedrock-token',
        'AWS_DEFAULT_REGION' => 'us-west-2',
        'ANTHROPIC_GOOGLE_CLOUD_PROJECT' => 'my-project-id',
        'ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj',
        'ANTHROPIC_GOOGLE_CLOUD_LOCATION' => 'us-east5',
        'CLOUD_ML_REGION' => 'us',
        'GOOGLE_CLOUD_PROJECT' => 'MY_PROJECT_ID',
    ], fn (): array => [
        Foundry::fromEnvironment('', ' '),
        Aws::fromEnvironment('', '', ''),
        BedrockMantle::fromEnvironment('', ''),
        Bedrock::fromEnvironment('', ''),
        GoogleCloud::fromEnvironment('', ' ', '', '', $google),
        Vertex::fromEnvironment('', '', '', $google),
    ]);
    // a base URL alone, and a resource given beside one in the environment
    $proxied = withPlatformEnvironment(['ANTHROPIC_AWS_API_KEY' => 'aws-key', 'ANTHROPIC_AWS_WORKSPACE_ID' => 'wrkspc_01AbCdEf23GhIj', 'ANTHROPIC_AWS_BASE_URL' => 'https://aws-proxy.example.com'], fn (): Aws => Aws::fromEnvironment(baseUrl: ''));
    $given = withPlatformEnvironment(['ANTHROPIC_FOUNDRY_API_KEY' => 'azure-key', 'ANTHROPIC_FOUNDRY_BASE_URL' => 'https://foundry-proxy.example.com'], fn (): Foundry => Foundry::fromEnvironment('example-resource'));

    expect($foundry->baseUri())->toBe('https://example-resource.services.ai.azure.com/anthropic/v1')
        // AWS_DEFAULT_REGION without AWS_REGION
        ->and($aws->baseUri())->toBe('https://aws-external-anthropic.us-west-2.api.aws/v1')
        ->and($aws->headers()['anthropic-workspace-id'])->toBe('wrkspc_01AbCdEf23GhIj')
        ->and($mantle->baseUri())->toBe('https://bedrock-mantle.us-west-2.api.aws/anthropic/v1')
        ->and($bedrock->baseUri())->toBe('https://bedrock-runtime.us-west-2.amazonaws.com')
        ->and($cloud->baseUri())->toBe('https://claude.googleapis.com/v1/projects/my-project-id/locations/us-east5/workspaces/wrkspc_01AbCdEf23GhIj/invoke/v1')
        ->and($vertex->baseUri())->toBe('https://aiplatform.us.rep.googleapis.com/v1')
        ->and($proxied->baseUri())->toBe('https://aws-proxy.example.com/v1')
        ->and($given->baseUri())->toBe('https://example-resource.services.ai.azure.com/anthropic/v1');
});

test('without google/auth installed, Google Cloud asks for it or a token provider', function () {
    // A process whose autoloader can't find google/auth, as an app without it.
    $script = <<<'PHP'
        <?php
        $loader = require $argv[1];
        $loader->unregister();
        spl_autoload_register(fn (string $class) => str_starts_with($class, 'Google\\Auth\\') ? null : $loader->loadClass($class));

        try {
            new Anthropic\Platforms\GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj');
        } catch (RuntimeException $exception) {
            echo $exception::class.': '.$exception->getMessage();
        }

        new Anthropic\Platforms\GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token');
        echo "\ntoken provider: ok";
        PHP;
    $file = tempnam(sys_get_temp_dir(), 'platform');
    file_put_contents($file, $script);

    try {
        $output = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' '.escapeshellarg(dirname(__DIR__, 2).'/vendor/autoload.php').' 2>&1');
    } finally {
        unlink($file);
    }

    expect($output)->toBe("RuntimeException: Claude Models on Google Cloud needs the google/auth package for its credentials: run `composer require google/auth`, or pass a token provider.\ntoken provider: ok");
});
