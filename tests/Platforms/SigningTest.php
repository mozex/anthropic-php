<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Platforms\Aws;
use Anthropic\Platforms\AwsSigner;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\BedrockMantle;
use Anthropic\Platforms\Platform;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\PropagationGetterInterface;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Psr\Http\Message\RequestInterface;

// AWS's Signature Version 4 test suite's post-vanilla case (credentials, time, region and service as it gives them)
// and the platform pages' regions and models; the session token is composed.

test('the signer gives AWS\'s documented signature for its post-vanilla request', function () {
    $signed = awsSignedAt('2015-08-30T12:36:00Z', fn (): RequestInterface => AwsSigner::make('a platform', 'service', 'us-east-1', 'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY')
        ->sign(new Request('POST', 'https://example.amazonaws.com/')));

    expect($signed->getHeaderLine('X-Amz-Date'))->toBe('20150830T123600Z')
        ->and($signed->getHeaderLine('Authorization'))->toBe('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders=host;x-amz-date, Signature=5da7c1a2acd57cee7505fc6676e4e544621c30862966e37dddb68e92efbe5d6b');
});

test('a platform without a key signs each request as sent, for its service and region, the trace context unsigned', function (Closure $platform, string $service, string $region, string $url) {
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform($platform())
        // a trace context a proxy may rewrite
        ->withHttpHeader('traceparent', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01')
        ->withHttpHeader('tracestate', 'congo=t61rcWkgMzE')
        ->withHttpHeader('baggage', 'userId=alice')
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make();

    awsSignedAt('2015-08-30T12:36:00Z', fn () => $client->withOptions(['headers' => ['x-api-key' => 'sk-ant-first-party']])->messages()->create(platformMessage('anthropic.claude-opus-5-5')));
    $request = sentRequest($history);
    $authorization = $request->getHeaderLine('Authorization');

    expect((string) $request->getUri())->toBe($url)
        ->and($authorization)->toStartWith("AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/{$region}/{$service}/aws4_request, SignedHeaders=")
        ->and($authorization)->not->toContain('traceparent')
        ->and($authorization)->not->toContain('tracestate')
        ->and($authorization)->not->toContain('baggage')
        ->and($request->getHeaderLine('baggage'))->toBe('userId=alice')
        ->and($request->getHeaderLine('tracestate'))->toBe('congo=t61rcWkgMzE')
        ->and($request->getHeaderLine('traceparent'))->toBe('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01')
        ->and($request->getHeaderLine('X-Amz-Security-Token'))->toBe('session-token')
        ->and($request->hasHeader('x-api-key'))->toBeFalse()
        ->and(awsSignedAt('2015-08-30T12:36:00Z', fn (): string => resignedAuthorization($request, $service, $region, 'session-token')))->toBe($authorization);
})->with([
    'Claude Platform on AWS' => [fn () => new Aws(workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: 'session-token'), 'aws-external-anthropic', 'us-west-2', 'https://aws-external-anthropic.us-west-2.api.aws/v1/messages'],
    'Claude in Amazon Bedrock' => [fn () => new BedrockMantle(region: 'us-east-1', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: 'session-token'), 'bedrock-mantle', 'us-east-1', 'https://bedrock-mantle.us-east-1.api.aws/anthropic/v1/messages'],
    // signed after the rewrite, so the path and body signed are the ones sent
    'Claude on Amazon Bedrock' => [fn () => new Bedrock(region: 'us-west-2', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: 'session-token'), 'bedrock', 'us-west-2', 'https://bedrock-runtime.us-west-2.amazonaws.com/model/anthropic.claude-opus-5-5/invoke'],
]);

test('Claude Platform on AWS signs with the workspace and without a key header, and each retry is signed again', function () {
    $history = [];
    $client = Anthropic::factory()
        ->withPlatform(new Aws(workspaceId: 'wrkspc_01AbCdEf23GhIj', region: 'us-west-2', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY'))
        ->withHttpClient(platformHttp($history,
            // composed: an overloaded answer, then the reply
            new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'),
            platformAnswer(),
        ))
        ->withMaxRetries(2)
        // the wait before the retry moves the clock on a minute
        ->withRetrySleep(function (int $milliseconds) {
            $GLOBALS['anthropicAwsSigningTime'] += 60;
        })
        ->make();

    awsSignedAt('2015-08-30T12:36:00Z', fn () => $client->messages()->create(platformMessage()));

    expect($history)->toHaveCount(2)
        ->and(sentRequest($history)->getHeaderLine('X-Amz-Date'))->toBe('20150830T123600Z')
        ->and(sentRequest($history, 1)->getHeaderLine('X-Amz-Date'))->toBe('20150830T123700Z')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toContain('anthropic-workspace-id')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_01AbCdEf23GhIj')
        ->and(sentRequest($history, 1)->hasHeader('X-Amz-Security-Token'))->toBeFalse()
        ->and(awsSignedAt('2015-08-30T12:37:00Z', fn (): string => resignedAuthorization(sentRequest($history, 1), 'aws-external-anthropic', 'us-west-2')))->toBe(sentRequest($history, 1)->getHeaderLine('Authorization'))
        ->and($client->settings()->workspaceId)->toBe('wrkspc_01AbCdEf23GhIj');
});

test('without keys, a profile or the AWS SDK\'s default chain gives the credentials', function () {
    $directory = sys_get_temp_dir().'/anthropic-aws-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents("{$directory}/credentials", "[anthropic]\naws_access_key_id = AKIDPROFILE\naws_secret_access_key = wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY\n");
    file_put_contents("{$directory}/config", '');

    try {
        $history = [];
        // composed: a profile in a credentials file, and keys in the environment
        withPlatformEnvironment(['AWS_SHARED_CREDENTIALS_FILE' => "{$directory}/credentials", 'AWS_CONFIG_FILE' => "{$directory}/config"], function () use (&$history) {
            platformClient(new BedrockMantle(region: 'us-east-1', awsProfile: 'anthropic'), $history, platformAnswer())->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
        });
        withPlatformEnvironment(['AWS_ACCESS_KEY_ID' => 'AKIDENVIRONMENT', 'AWS_SECRET_ACCESS_KEY' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'AWS_REGION' => 'us-east-1'], function () use (&$history) {
            platformClient(BedrockMantle::fromEnvironment(), $history, platformAnswer())->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
        });
    } finally {
        array_map(unlink(...), glob("{$directory}/*") ?: []);
        rmdir($directory);
    }

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toContain('Credential=AKIDPROFILE/')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toContain('Credential=AKIDENVIRONMENT/');
});

test('an SSO profile signs with the role AWS\'s portal gives it', function () {
    $home = sys_get_temp_dir().'/anthropic-sso-'.bin2hex(random_bytes(4));
    $startUrl = 'https://example.awsapps.com/start';
    $token = "{$home}/.aws/sso/cache/".sha1($startUrl).'.json';
    mkdir(dirname($token), recursive: true);
    // composed: a profile and a cached login as `aws sso login` leaves them, and the portal's answer
    file_put_contents("{$home}/.aws/config", "[profile sso]\nsso_start_url = {$startUrl}\nsso_region = us-east-1\nsso_account_id = 123456789012\nsso_role_name = Claude\nregion = us-east-1\n");
    file_put_contents($token, json_encode(['accessToken' => 'sso-token', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]));
    file_put_contents("{$home}/portal.php", <<<'PHP'
        <?php
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $connection = stream_socket_accept($server, 20);
        while (! in_array(fgets($connection), ["\r\n", false], true));
        $body = json_encode(['roleCredentials' => ['accessKeyId' => 'AKIDSSO', 'secretAccessKey' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'sessionToken' => 'sso-session', 'expiration' => (time() + 3600) * 1000]]);
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
        fclose($connection);
        PHP);
    $portal = proc_open([PHP_BINARY, "{$home}/portal.php"], [1 => ['pipe', 'w']], $pipes);
    $history = [];

    try {
        $address = trim((string) fgets($pipes[1]));
        withPlatformEnvironment(['HOME' => $home, 'AWS_CONFIG_FILE' => "{$home}/.aws/config", 'AWS_ENDPOINT_URL_SSO' => "http://{$address}"], function () use (&$history) {
            platformClient(new BedrockMantle(region: 'us-east-1', awsProfile: 'sso'), $history, platformAnswer())->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
        });
    } finally {
        fclose($pipes[1]);
        proc_terminate($portal);
        proc_close($portal);
        array_map(unlink(...), [$token, "{$home}/.aws/config", "{$home}/portal.php"]);
        array_map(rmdir(...), ["{$home}/.aws/sso/cache", "{$home}/.aws/sso", "{$home}/.aws", $home]);
    }

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toContain('Credential=AKIDSSO/')
        ->and(sentRequest($history)->getHeaderLine('X-Amz-Security-Token'))->toBe('sso-session');
});

test('the headers of the propagator the app registered are left unsigned too', function () {
    $history = [];
    // composed: a B3 propagator's single header
    $propagator = new class implements TextMapPropagatorInterface
    {
        public function fields(): array
        {
            return ['b3'];
        }

        public function inject(mixed &$carrier, ?PropagationSetterInterface $setter = null, ?ContextInterface $context = null): void {}

        public function extract($carrier, ?PropagationGetterInterface $getter = null, ?ContextInterface $context = null): ContextInterface
        {
            return $context ?? Context::getCurrent();
        }
    };
    $client = Anthropic::factory()
        ->withPlatform(new BedrockMantle(region: 'us-east-1', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY'))
        ->withHttpHeader('b3', '80f198ee56343ba864fe8b2a57d3eff7-e457b5a2e4d86bd1-1')
        ->withHttpHeader('x-kept', 'signed')
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make();
    $scope = Configurator::create()->withPropagator($propagator)->activate();

    try {
        $client->messages()->create(platformMessage('anthropic.claude-opus-5-5'));
    } finally {
        $scope->detach();
    }

    preg_match('/SignedHeaders=([^,]+)/', sentRequest($history)->getHeaderLine('Authorization'), $signed);

    expect(explode(';', $signed[1] ?? ''))->toContain('x-kept')->not->toContain('b3')
        ->and(sentRequest($history)->getHeaderLine('b3'))->toBe('80f198ee56343ba864fe8b2a57d3eff7-e457b5a2e4d86bd1-1');
});

test('without aws/aws-sdk-php installed, a key still goes and a stream still decodes, and signing asks for the package', function () {
    // A process whose autoloader can't find the AWS SDK, as an app without it.
    $script = <<<'PHP'
        <?php
        $loader = require $argv[1];
        $loader->unregister();
        spl_autoload_register(fn (string $class) => str_starts_with($class, 'Aws\\') ? null : $loader->loadClass($class));
        require $argv[2];

        // a configuration mistake is named before the missing package
        foreach ([['workspaceId' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2', 'awsAccessKey' => 'AKIDEXAMPLE'], ['workspaceId' => 'wrkspc_01AbCdEf23GhIj', 'region' => 'us-west-2']] as $arguments) {
            try {
                new Anthropic\Platforms\Aws(...$arguments);
            } catch (Throwable $exception) {
                echo $exception::class.': '.$exception->getMessage()."\n";
            }
        }

        $events = "data: {\"type\": \"message_stop\"}\n";
        $body = new Anthropic\Platforms\BedrockStream(GuzzleHttp\Psr7\Utils::streamFor(bedrockEventStream($events)));
        new Anthropic\Platforms\Bedrock(apiKey: 'bedrock-token', region: 'us-west-2');
        // a bearer token needs no SDK, nor does finding no region
        echo (new Anthropic\Platforms\Bedrock(apiKey: 'bedrock-token'))->baseUri()."\n";
        echo $body->getContents();
        PHP;
    $file = tempnam(sys_get_temp_dir(), 'platform');
    file_put_contents($file, $script);

    try {
        $output = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' '.escapeshellarg(dirname(__DIR__, 2).'/vendor/autoload.php').' '.escapeshellarg(dirname(__DIR__).'/Helpers/Platforms.php').' 2>&1');
    } finally {
        unlink($file);
    }

    expect($output)->toBe("Anthropic\\Exceptions\\InvalidArgumentException: Pass Claude Platform on AWS both an AWS access key ID and its secret access key.\nRuntimeException: Claude Platform on AWS needs the aws/aws-sdk-php package to sign with AWS credentials: run `composer require aws/aws-sdk-php`, or pass an API key.\nhttps://bedrock-runtime.us-east-1.amazonaws.com\nevent: message_stop\ndata: {\"type\": \"message_stop\"}\n\n");
});

test('a request\'s own credential header never reaches the new platforms', function (Platform $platform, string $header) {
    $history = [];
    $client = platformClient($platform, $history, platformAnswer());

    $client->withOptions(['headers' => [$header => 'sk-ant-first-party']])->messages()->create(platformMessage('anthropic.claude-opus-5-5'));

    expect(sentRequest($history)->getHeaderLine($header))->not->toContain('sk-ant-first-party');
})->with([
    'Claude in Amazon Bedrock with a token, a request\'s Authorization' => [fn () => new BedrockMantle(apiKey: 'bedrock-token', region: 'us-east-1'), 'Authorization'],
    'Claude on Amazon Bedrock with a token, a request\'s x-api-key' => [fn () => new Bedrock(apiKey: 'bedrock-token', region: 'us-west-2'), 'x-api-key'],
    'Claude on Amazon Bedrock signing, a request\'s Authorization' => [fn () => new Bedrock(region: 'us-west-2', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY'), 'Authorization'],
]);

test('an AWS credential a header can not carry is refused by name, never by its value', function (Platform $platform, string $message) {
    $history = [];

    try {
        platformClient($platform, $history, platformAnswer())->messages()->create(['model' => 'claude-opus-5-5', 'max_tokens' => 10, 'messages' => []]);
        $this->fail('Nothing was thrown.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe($message);
    }

    expect($history)->toBe([]);
})->with([
    'a session token' => [fn () => new Bedrock(region: 'us-east-1', awsAccessKey: 'AKIDEXAMPLE', awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', awsSessionToken: "session-secret\nwrapped"), "The AWS session token holds a line break or another character a header can't carry."],
    'an access key ID' => [fn () => new Aws(workspaceId: 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ', region: 'us-east-1', awsAccessKey: "AKID\nEXAMPLE", awsSecretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY'), "The AWS access key ID holds a line break or another character a header can't carry."],
]);
