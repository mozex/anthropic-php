<?php

declare(strict_types=1);

use Anthropic\Exceptions\BadRequestException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\BedrockMantle;
use Anthropic\Platforms\Vertex;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// The regions, projects and model IDs are the Bedrock and Google managed pages' examples; the tokens are composed.

/**
 * The JSON a sent request carried, objects kept as objects.
 *
 * @param  array<int, array<string, mixed>>  $history
 */
function sentBody(array $history, int $index = 0): stdClass
{
    return json_decode((string) sentRequest($history, $index)->getBody(), flags: JSON_THROW_ON_ERROR);
}

test('Bedrock\'s InvokeModel takes the model in its path and the version and betas in its body', function () {
    $history = [];
    $client = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), $history, platformAnswer(['x-amzn-requestid' => 'aws-1']));

    $response = $client->messages()->create([
        ...platformMessage('us.anthropic.claude-sonnet-4-5-20250929-v1:0'),
        'betas' => ['context-1m-2025-08-07'],
        // an empty object stays one
        'tools' => [['name' => 'get_time', 'description' => 'The current time', 'input_schema' => ['type' => 'object', 'properties' => new ArrayObject]]],
    ]);
    $request = sentRequest($history);
    $body = sentBody($history);

    expect((string) $request->getUri())->toBe('https://bedrock-runtime.us-west-2.amazonaws.com/model/us.anthropic.claude-sonnet-4-5-20250929-v1:0/invoke')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer bedrock-token')
        ->and($request->getHeaderLine('X-Amzn-Bedrock-Accept'))->toBe('application/json')
        ->and($request->hasHeader('anthropic-version'))->toBeFalse()
        ->and($request->hasHeader('anthropic-beta'))->toBeFalse()
        ->and($request->hasHeader('anthropic-workspace-id'))->toBeFalse()
        ->and($request->hasHeader('x-api-key'))->toBeFalse()
        ->and(property_exists($body, 'model'))->toBeFalse()
        ->and($body->anthropic_version)->toBe('bedrock-2023-05-31')
        ->and($body->anthropic_beta)->toBe(['context-1m-2025-08-07'])
        ->and(json_encode($body->tools[0]->input_schema->properties))->toBe('{}')
        ->and($response->meta()->requestId)->toBe('aws-1');
});

test('Bedrock and Vertex drop the first-party headers and the beta query, keep any other query, and take a base URL without a scheme', function (Closure $platform, string $path) {
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform($platform())
        ->withQueryParam('beta', 'true')
        ->withQueryParam('trace', 'on')
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make();

    $client->withOptions(['workspace_id' => 'wrkspc_01AbCdEf23GhIj', 'user_profile_id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9'])->messages()->create(platformMessage('global.anthropic.claude-opus-4-6-v1'));
    $request = sentRequest($history);

    expect($request->getUri()->getPath())->toBe($path)
        ->and($request->getUri()->getQuery())->toBe('trace=on')
        ->and($request->hasHeader('anthropic-workspace-id'))->toBeFalse()
        ->and($request->hasHeader('anthropic-user-profile-id'))->toBe(str_contains($path, 'publishers'));
})->with([
    // composed: proxies of your own, written as the factory's withBaseUri() takes a host
    'Bedrock' => [fn () => new Bedrock(apiKey: 'bedrock-token', baseUrl: 'bedrock-proxy.example.com'), '/model/global.anthropic.claude-opus-4-6-v1/invoke'],
    'Vertex' => [fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', baseUrl: 'vertex-proxy.example.com/v1', tokenProvider: fn (): string => 'google-token'), '/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/global.anthropic.claude-opus-4-6-v1:rawPredict'],
]);

test('Bedrock streams through invoke-with-response-stream, its event stream read as the Messages events', function () {
    $history = [];
    $events = (string) file_get_contents(__DIR__.'/../Helpers/Streams/MessagesCompletionCreate.txt');
    $client = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), $history, new Response(200, ['Content-Type' => 'application/vnd.amazon.eventstream'], bedrockEventStream($events)));

    $stream = $client->messages()->createStreamed(platformMessage('global.anthropic.claude-opus-4-6-v1'));

    expect($stream->finalText())->not->toBe('')
        ->and((string) sentRequest($history)->getUri())->toBe('https://bedrock-runtime.us-west-2.amazonaws.com/model/global.anthropic.claude-opus-4-6-v1/invoke-with-response-stream')
        ->and(property_exists(sentBody($history), 'stream'))->toBeFalse();
});

test('Bedrock counts tokens through count-tokens, the body wrapped, the count read back', function () {
    $history = [];
    // composed: Bedrock's count, camel-cased
    $client = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), $history, new Response(200, ['Content-Type' => 'application/json'], '{"inputTokens":14}'));

    $count = $client->messages()->countTokens(['model' => 'global.anthropic.claude-opus-4-6-v1', 'messages' => [['role' => 'user', 'content' => 'Hello, world']]]);
    $inner = json_decode(base64_decode(sentBody($history)->input->invokeModel->body), true);

    expect($count->inputTokens)->toBe(14)
        ->and((string) sentRequest($history)->getUri())->toBe('https://bedrock-runtime.us-west-2.amazonaws.com/model/global.anthropic.claude-opus-4-6-v1/count-tokens')
        ->and($inner)->toBe(['messages' => [['role' => 'user', 'content' => 'Hello, world']], 'anthropic_version' => 'bedrock-2023-05-31', 'max_tokens' => 1024]);
});

test('Bedrock counts tokens with a max_tokens above the thinking budget, as InvokeModel requires', function (array $thinking, int $maxTokens) {
    $history = [];
    $client = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), $history, new Response(200, ['Content-Type' => 'application/json'], '{"inputTokens":14}'));

    $client->messages()->countTokens(['model' => 'global.anthropic.claude-opus-4-6-v1', 'thinking' => $thinking, 'messages' => [['role' => 'user', 'content' => 'Hello, world']]]);

    expect(json_decode(base64_decode(sentBody($history)->input->invokeModel->body), true))->toMatchArray(['thinking' => $thinking, 'max_tokens' => $maxTokens]);
})->with([
    'a budget above it' => [['type' => 'enabled', 'budget_tokens' => 16000], 16001],
    'the smallest budget' => [['type' => 'enabled', 'budget_tokens' => 1024], 1025],
    'no budget' => [['type' => 'adaptive'], 1024],
]);

test('a token count on Bedrock keeps its own max_tokens when it\'s above the thinking budget', function (int $given, array $thinking, int $sent) {
    $history = [];
    $client = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), $history, new Response(200, ['Content-Type' => 'application/json'], '{"inputTokens":14}'));

    $client->messages()->countTokens(['model' => 'global.anthropic.claude-opus-4-6-v1', 'max_tokens' => $given, ...$thinking, 'messages' => [['role' => 'user', 'content' => 'Hello, world']]]);

    expect(json_decode(base64_decode(sentBody($history)->input->invokeModel->body), true)['max_tokens'])->toBe($sent);
})->with([
    'above the budget' => [32000, ['thinking' => ['type' => 'enabled', 'budget_tokens' => 16000]], 32000],
    'the budget itself' => [16000, ['thinking' => ['type' => 'enabled', 'budget_tokens' => 16000]], 16001],
    'without a budget' => [200, [], 200],
    'none that counts' => [0, [], 1024],
]);

test('a model that would lead to another path is refused on Bedrock and Vertex, and an ARN goes as one segment', function (Closure $platform, string $arn) {
    $history = [];
    $client = platformClient($platform(), $history, platformAnswer());

    foreach (['.', ' .. ', ';x', '..;x'] as $model) {
        expect(fn () => $client->messages()->create(platformMessage($model)))->toThrow(InvalidArgumentException::class, 'to another path');
    }

    // composed: an application inference profile
    $client->messages()->create(platformMessage('arn:aws:bedrock:us-east-1:123456789012:application-inference-profile/a1b2c3'));

    expect($history)->toHaveCount(1)
        ->and((string) sentRequest($history)->getUri())->toBe($arn);
})->with([
    'Bedrock' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), 'https://bedrock-runtime.us-west-2.amazonaws.com/model/arn:aws:bedrock:us-east-1:123456789012:application-inference-profile%2Fa1b2c3/invoke'],
    'Vertex' => [fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'), 'https://aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/arn:aws:bedrock:us-east-1:123456789012:application-inference-profile%2Fa1b2c3:rawPredict'],
]);

test('Bedrock sends another API version when one is set, and keeps a version or betas the body names', function () {
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform(new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'))
        ->withApiVersion('2026-10-21')
        ->withHttpHeader('anthropic-beta', 'context-1m-2025-08-07')
        ->withHttpClient(platformHttp($history, platformAnswer(), platformAnswer()))
        ->make();

    $client->messages()->create(platformMessage('global.anthropic.claude-opus-4-6-v1'));
    $client->messages()->create([...platformMessage('global.anthropic.claude-opus-4-6-v1'), 'anthropic_version' => 'bedrock-2023-05-31', 'anthropic_beta' => [], 'thread' => null]);

    expect(sentBody($history)->anthropic_version)->toBe('2026-10-21')
        ->and(sentBody($history, 1)->anthropic_version)->toBe('bedrock-2023-05-31')
        ->and(sentBody($history, 1)->anthropic_beta)->toBe([])
        // a null thread isn't sent
        ->and(property_exists(sentBody($history, 1), 'thread'))->toBeFalse();
});

test('Bedrock and Vertex refuse what they don\'t serve, and answer a threaded request as the API does, sending nothing', function (Closure $platform, string $name) {
    $history = [];
    $client = platformClient($platform(), $history, platformAnswer());

    expect(fn () => $client->models()->list())->toThrow(InvalidArgumentException::class, "{$name} serves Messages and token counting only, so models can't go")
        ->and(fn () => $client->messages()->thread(platformMessage('claude-opus-4-1@20250805'))->send())->toThrow(BadRequestException::class, "Message threads are not available on {$name}.")
        ->and($history)->toBe([]);

    // a thread built to go on unthreaded, as the tool runner builds its own, does
    $reply = $client->messages()->thread(platformMessage('claude-opus-4-1@20250805'), continueUnthreaded: true)->send();

    expect($reply->id)->toBe(messagesCompletion()['id'])
        ->and($history)->toHaveCount(1)
        ->and(property_exists(sentBody($history), 'thread'))->toBeFalse();
})->with([
    'Bedrock' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), 'Claude on Amazon Bedrock'],
    'Vertex' => [fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'), 'Claude Models on Google Cloud (Google managed)'],
]);

test('Claude in Amazon Bedrock answers a threaded request as the API does, sending nothing, so a tool runner goes on without one', function () {
    $history = [];
    $client = platformClient(new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'), $history, platformAnswer());

    expect(fn () => $client->messages()->thread(platformMessage('anthropic.claude-opus-5-5'))->send())->toThrow(BadRequestException::class, 'Message threads are not available on Claude in Amazon Bedrock.')
        ->and($history)->toBe([]);

    $client->messages()->toolRunner(platformMessage('anthropic.claude-opus-5-5'), [])->runUntilDone();

    expect($history)->toHaveCount(1)
        ->and(property_exists(sentBody($history), 'thread'))->toBeFalse()
        ->and(sentRequest($history)->hasHeader('anthropic-beta'))->toBeFalse();
});

test('Claude in Amazon Bedrock takes any other body as it came, ready to read, and drops a null thread', function () {
    $sent = [];
    // a client that sends what's left of the body, without rewinding it
    $http = new class($sent) implements ClientInterface
    {
        /**
         * @param  list<string>  $sent
         */
        public function __construct(private array &$sent) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent[] = $request->getBody()->getContents();

            return platformAnswer();
        }
    };
    $client = Anthropic::factory()->withPlatform(new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'))->withHttpClient($http)->make();
    $threadTool = ['name' => 'post', 'input_schema' => ['type' => 'object', 'properties' => ['thread' => ['type' => 'string']]]];

    $client->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
    $client->messages()->create([...platformMessage('anthropic.claude-opus-5-5'), 'tools' => [$threadTool]]);
    $client->messages()->create([...platformMessage('anthropic.claude-opus-5-5'), 'thread' => null]);

    expect(array_map(fn (string $body): array => json_decode($body, true), $sent))->toBe([
        platformMessage('anthropic.claude-opus-5-5'),
        [...platformMessage('anthropic.claude-opus-5-5'), 'tools' => [$threadTool]],
        platformMessage('anthropic.claude-opus-5-5'),
    ]);
});

test('Claude in Amazon Bedrock sends the bearer token in x-api-key to its Messages endpoint', function () {
    $history = [];
    $client = platformClient(new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'), $history, platformAnswer());

    $client->withOptions(['headers' => ['Authorization' => 'Bearer sk-ant-first-party']])->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
    $request = sentRequest($history);

    expect((string) $request->getUri())->toBe('https://bedrock-mantle.us-east-1.api.aws/anthropic/v1/messages')
        ->and($request->getHeaderLine('x-api-key'))->toBe('bedrock-token')
        ->and($request->hasHeader('Authorization'))->toBeFalse()
        ->and($request->getHeaderLine('anthropic-version'))->toBe('2023-06-01')
        ->and(sentBody($history)->model)->toBe('anthropic.claude-opus-5-5');
});

test('Bedrock gets a request\'s user profile in the body, where it reads it, before the request is signed', function (Closure $platform, string $service) {
    $history = [];
    $client = platformClient($platform(), $history, platformAnswer(), platformAnswer(), platformAnswer())->withOptions(['user_profile_id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9']);
    // an empty object stays one
    $message = [...platformMessage('anthropic.claude-opus-5-5'), 'tools' => [['name' => 'get_time', 'description' => 'The current time', 'input_schema' => ['type' => 'object', 'properties' => new ArrayObject]]]];

    awsSignedAt('2015-08-30T12:36:00Z', function () use ($client, $message): void {
        $client->messages()->create($message);
        // composed: a body that names one already keeps it, and a null one names none
        $client->messages()->create([...$message, 'user_profile_id' => 'uprof_from_the_body']);
        $client->messages()->create([...$message, 'user_profile_id' => null]);
    });
    $request = sentRequest($history);

    expect($request->hasHeader('anthropic-user-profile-id'))->toBeFalse()
        ->and(sentBody($history)->user_profile_id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and(json_encode(sentBody($history)->tools[0]->input_schema->properties))->toBe('{}')
        ->and(sentBody($history, 1)->user_profile_id)->toBe('uprof_from_the_body')
        ->and(sentBody($history, 2)->user_profile_id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9');

    if ($service !== '') {
        // the signature covers the body that went
        expect(awsSignedAt('2015-08-30T12:36:00Z', fn (): string => resignedAuthorization($request, $service, 'us-east-1', 'session-token')))->toBe($request->getHeaderLine('Authorization'));
    }
})->with([
    'Claude in Amazon Bedrock' => [fn () => new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'), ''],
    'Claude in Amazon Bedrock, signed' => [fn () => new BedrockMantle(region: 'us-east-1', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: 'session-token'), 'bedrock-mantle'],
    'InvokeModel' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-east-1'), ''],
    'InvokeModel, signed' => [fn () => new Bedrock(region: 'us-east-1', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: 'session-token'), 'bedrock'],
]);

test('a user profile goes with a stream, and with a token count only where the official SDK sends it', function () {
    $history = [];
    $options = ['user_profile_id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9'];
    $count = ['model' => 'anthropic.claude-opus-5-5', 'messages' => [['role' => 'user', 'content' => 'Hello, world']]];
    // composed: Bedrock's counts, as the Messages API and InvokeModel answer them
    $mantle = platformClient(new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'), $history, new Response(200, ['Content-Type' => 'application/json'], '{"input_tokens":14}'));
    $mantle->withOptions($options)->messages()->countTokens($count);

    $invoked = [];
    $bedrock = platformClient(new Bedrock(apiKey: 'bedrock-token', region: 'us-east-1'), $invoked, new Response(200, ['Content-Type' => 'application/json'], '{"inputTokens":14}'), new Response(200, ['Content-Type' => 'application/vnd.amazon.eventstream'], ''));
    $bedrock->withOptions($options)->messages()->countTokens($count);
    $bedrock->withOptions($options)->messages()->createStreamed(platformMessage('anthropic.claude-opus-5-5'));

    expect(sentBody($history)->user_profile_id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->and(sentRequest($history)->hasHeader('anthropic-user-profile-id'))->toBeFalse()
        ->and(json_decode((string) base64_decode(sentBody($invoked)->input->invokeModel->body), true))->not->toHaveKey('user_profile_id')
        ->and(sentRequest($invoked, 1)->getUri()->getPath())->toEndWith('/invoke-with-response-stream')
        ->and(sentBody($invoked, 1)->user_profile_id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9');
});

test('Vertex takes the model in its rawPredict path and the version in its body, by region', function (string $region, string $url) {
    $history = [];
    $client = platformClient(new Vertex(region: $region, project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'), $history, platformAnswer());

    $client->messages()->create(platformMessage());
    $request = sentRequest($history);

    expect((string) $request->getUri())->toBe($url)
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer google-token')
        ->and($request->hasHeader('anthropic-version'))->toBeFalse()
        ->and($request->hasHeader('x-api-key'))->toBeFalse()
        ->and(property_exists(sentBody($history), 'model'))->toBeFalse()
        ->and(sentBody($history)->anthropic_version)->toBe('vertex-2023-10-16');
})->with([
    'global' => ['global', 'https://aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/claude-opus-5-5:rawPredict'],
    'multi-region' => ['us', 'https://aiplatform.us.rep.googleapis.com/v1/projects/MY_PROJECT_ID/locations/us/publishers/anthropic/models/claude-opus-5-5:rawPredict'],
    'the European multi-region' => ['eu', 'https://aiplatform.eu.rep.googleapis.com/v1/projects/MY_PROJECT_ID/locations/eu/publishers/anthropic/models/claude-opus-5-5:rawPredict'],
    'regional' => ['us-east5', 'https://us-east5-aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/us-east5/publishers/anthropic/models/claude-opus-5-5:rawPredict'],
]);

test('Vertex streams through streamRawPredict, keeps a model ID\'s @, and counts tokens with the model in the body', function () {
    $history = [];
    $client = platformClient(new Vertex(region: 'global', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'), $history,
        new Response(200, ['Content-Type' => 'text/event-stream'], (string) file_get_contents(__DIR__.'/../Helpers/Streams/MessagesCompletionCreate.txt')),
        // composed: a count
        new Response(200, ['Content-Type' => 'application/json'], '{"input_tokens":14}'),
    );

    $stream = $client->messages()->createStreamed(platformMessage('claude-opus-4-1@20250805'));
    $stream->finalMessage();
    $count = $client->messages()->countTokens(['model' => 'claude-opus-4-1@20250805', 'messages' => [['role' => 'user', 'content' => 'Hey Claude!']]]);

    expect((string) sentRequest($history)->getUri())->toBe('https://aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/claude-opus-4-1@20250805:streamRawPredict')
        ->and(sentBody($history)->stream)->toBeTrue()
        ->and((string) sentRequest($history, 1)->getUri())->toBe('https://aiplatform.googleapis.com/v1/projects/MY_PROJECT_ID/locations/global/publishers/anthropic/models/count-tokens:rawPredict')
        ->and(sentBody($history, 1)->model)->toBe('claude-opus-4-1@20250805')
        ->and(sentBody($history, 1)->anthropic_version)->toBe('vertex-2023-10-16')
        ->and($count->inputTokens)->toBe(14);
});

test('Bedrock takes its region from AWS_REGION, else AWS\'s config file, the profile it signs with first', function () {
    $file = tempnam(sys_get_temp_dir(), 'aws-config');
    // composed: a config file as `aws configure` writes one
    file_put_contents($file, "[default]\nregion = ap-southeast-2\n\n[profile eu]\nregion = eu-central-1\n");

    try {
        [$default, $profiled] = withPlatformEnvironment(['AWS_CONFIG_FILE' => $file], fn (): array => [
            (new Bedrock(apiKey: 'bedrock-token'))->baseUri(),
            (new Bedrock(apiKey: 'bedrock-token', awsProfile: 'eu'))->baseUri(),
        ]);
        $environment = withPlatformEnvironment(['AWS_CONFIG_FILE' => $file, 'AWS_REGION' => 'us-west-2'], fn (): string => (new Bedrock(apiKey: 'bedrock-token', awsProfile: 'eu'))->baseUri());
    } finally {
        unlink($file);
    }

    expect($default)->toBe('https://bedrock-runtime.ap-southeast-2.amazonaws.com')
        ->and($profiled)->toBe('https://bedrock-runtime.eu-central-1.amazonaws.com')
        ->and($environment)->toBe('https://bedrock-runtime.us-west-2.amazonaws.com');
});

test('the new platforms read their environment variables, and refuse what they can\'t build', function () {
    [$bedrock, $mantle, $vertex] = withPlatformEnvironment([
        'AWS_BEARER_TOKEN_BEDROCK' => 'bedrock-token',
        'AWS_REGION' => 'us-west-2',
        'CLOUD_ML_REGION' => 'us-east5',
        'GCLOUD_PROJECT' => 'MY_PROJECT_ID',
    ], fn (): array => [Bedrock::fromEnvironment(), BedrockMantle::fromEnvironment(), Vertex::fromEnvironment(tokenProvider: fn (): string => 'google-token')]);

    // composed: proxies of your own
    [$bedrockUrl, $mantleUrl, $vertexUrl, $mantleKey] = withPlatformEnvironment([
        'ANTHROPIC_AWS_API_KEY' => 'aws-key',
        'AWS_BEARER_TOKEN_BEDROCK' => 'bedrock-token',
        'ANTHROPIC_BEDROCK_BASE_URL' => 'https://bedrock-proxy.example.com',
        'ANTHROPIC_BEDROCK_MANTLE_BASE_URL' => 'https://mantle-proxy.example.com/anthropic',
        'ANTHROPIC_VERTEX_BASE_URL' => 'https://vertex-proxy.example.com/v1',
        'CLOUD_ML_REGION' => 'global',
        'GOOGLE_CLOUD_PROJECT' => 'MY_PROJECT_ID',
    ], fn (): array => [
        Bedrock::fromEnvironment(),
        BedrockMantle::fromEnvironment(),
        Vertex::fromEnvironment(tokenProvider: fn (): string => 'google-token'),
        // ANTHROPIC_AWS_API_KEY after AWS_BEARER_TOKEN_BEDROCK
        withPlatformEnvironment(['ANTHROPIC_AWS_API_KEY' => 'aws-key', 'AWS_REGION' => 'us-east-1'], fn (): BedrockMantle => BedrockMantle::fromEnvironment()),
    ]);

    expect($bedrock->baseUri())->toBe('https://bedrock-runtime.us-west-2.amazonaws.com')
        ->and($bedrock->headers())->toBe(['Authorization' => 'Bearer bedrock-token'])
        ->and($mantle->baseUri())->toBe('https://bedrock-mantle.us-west-2.api.aws/anthropic/v1')
        ->and($mantle->headers())->toBe(['x-api-key' => 'bedrock-token'])
        ->and($vertex->baseUri())->toBe('https://us-east5-aiplatform.googleapis.com/v1')
        ->and($bedrockUrl->baseUri())->toBe('https://bedrock-proxy.example.com')
        ->and($mantleUrl->baseUri())->toBe('https://mantle-proxy.example.com/anthropic/v1')
        ->and($vertexUrl->baseUri())->toBe('https://vertex-proxy.example.com/v1')
        ->and($mantleKey->headers())->toBe(['x-api-key' => 'aws-key'])
        // the official SDK's default region, else AWS's own configuration's when the AWS SDK is installed
        ->and(withPlatformEnvironment([], fn (): string => (new Bedrock(apiKey: 'bedrock-token'))->baseUri()))->toBe('https://bedrock-runtime.us-east-1.amazonaws.com')
        ->and(withPlatformEnvironment(['AWS_REGION' => 'eu-west-1'], fn (): string => (new Bedrock(apiKey: 'bedrock-token'))->baseUri()))->toBe('https://bedrock-runtime.eu-west-1.amazonaws.com')
        ->and(fn () => new BedrockMantle(apiKey: 'bedrock-token'))->toThrow(InvalidArgumentException::class, 'its region or a base URL')
        ->and(fn () => new Vertex(project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token'))->toThrow(InvalidArgumentException::class, 'CLOUD_ML_REGION')
        ->and(fn () => new Vertex(region: 'global', tokenProvider: fn (): string => 'google-token'))->toThrow(InvalidArgumentException::class, 'GOOGLE_CLOUD_PROJECT')
        ->and(fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token', credentials: new stdClass))->toThrow(InvalidArgumentException::class, 'not both');
});

test('a paused turn goes on through Bedrock and Vertex, its blocks sent back as they came', function (Closure $platform, bool $streamed) {
    // composed: a call whose input an encoder could change, before a text cut at max_tokens
    $call = ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'scale', 'input' => ['ratio' => 1.0, 'options' => new ArrayObject]];
    $replies = [resumable('max_tokens', [$call, ['type' => 'text', 'text' => 'An index']], 'Er0BCkYIBxgC', cut: 6), resumable('tool_use', [['type' => 'text', 'text' => 'An index']], replayed: 6)];
    $bedrock = $platform() instanceof Bedrock;
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform($platform())
        ->withAutoResume(2)
        ->withHttpClient(platformHttp($history, ...array_map(fn (array $reply, int $index): Response => match (true) {
            ! $streamed => new Response(200, ['Content-Type' => 'application/json'], json_encode(resumableMessage($index + 1, $reply), JSON_PRESERVE_ZERO_FRACTION)),
            $bedrock => new Response(200, ['Content-Type' => 'application/vnd.amazon.eventstream'], bedrockEventStream(resumableEvents($index + 1, $reply))),
            default => new Response(200, ['Content-Type' => 'text/event-stream'], resumableEvents($index + 1, $reply)),
        }, $replies, [0, 1])))
        ->make();

    $reply = $streamed
        ? $client->messages()->createStreamed(platformMessage('claude-opus-5-5'))->finalMessage()
        : $client->messages()->create(platformMessage('claude-opus-5-5'));
    $body = (string) sentRequest($history, 1)->getBody();

    expect($reply->content[1]->text)->toBe('An index')
        ->and($reply->stop_reason)->toBe('tool_use')
        ->and($body)->toContain('"input":{"ratio":1.0,"options":{}}')
        ->and($body)->toContain('"resumption":{"type":"enabled","token":"Er0BCkYIBxgC"}')
        // Vertex can miss the prompt cache when it comes first
        ->and(strpos($body, '"resumption"'))->toBeGreaterThan(strpos($body, '"messages"'))
        ->and($bedrock ? sentBody($history, 1)->anthropic_beta : explode(',', sentRequest($history, 1)->getHeaderLine('anthropic-beta')))->toBe(['resumption-2026-10-08']);
})->with([
    'Bedrock' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2')],
    'Vertex' => [fn () => new Vertex(region: 'global', project: 'MY_PROJECT_ID', tokenProvider: fn (): string => 'google-token')],
])->with(['whole' => [false], 'streamed' => [true]]);
