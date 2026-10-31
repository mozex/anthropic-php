<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Contracts\TransporterContract;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;
use Anthropic\ValueObjects\Transporter\Response;
use Psr\Http\Message\ResponseInterface;

// No test reads or rewrites a real `ant` profile: the credentials' config directory is one of the suite's own that
// doesn't exist, and no profile or federation variable from the machine running the tests reaches one. A test that needs a
// profile writes it into a directory of its own.
(function (): void {
    foreach (['ANTHROPIC_PROFILE', 'ANTHROPIC_FEDERATION_RULE_ID', 'ANTHROPIC_ORGANIZATION_ID', 'ANTHROPIC_SERVICE_ACCOUNT_ID', 'ANTHROPIC_IDENTITY_TOKEN_FILE', 'ANTHROPIC_IDENTITY_TOKEN', 'ANTHROPIC_WORKSPACE_ID'] as $name) {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }

    $directory = sys_get_temp_dir().'/anthropic-php-tests-'.getmypid().'-config';
    $_ENV['ANTHROPIC_CONFIG_DIR'] = $_SERVER['ANTHROPIC_CONFIG_DIR'] = $directory;
    putenv("ANTHROPIC_CONFIG_DIR={$directory}");

    // nor AWS's: its SDK reads ~/.aws/config and ~/.aws/credentials unless these name other files
    foreach (['AWS_CONFIG_FILE' => 'aws-config', 'AWS_SHARED_CREDENTIALS_FILE' => 'aws-credentials'] as $name => $file) {
        $path = "{$directory}-{$file}";
        $_ENV[$name] = $_SERVER[$name] = $path;
        putenv("{$name}={$path}");
    }
})();

function mockClient(string $method, string $resource, array $params, Response|ResponseInterface|string $response, $methodName = 'requestObject', bool $validateParams = true)
{
    $transporter = Mockery::mock(TransporterContract::class);

    // A stream asks the transporter for its completion handler.
    $transporter->shouldReceive('streamCompletionHandler')->andReturn(null);

    $transporter
        ->shouldReceive($methodName)
        ->once()
        ->withArgs(function (Payload $payload) use ($validateParams, $method, $resource, $params) {
            $baseUri = BaseUri::from('api.anthropic.com/v1');
            $headers = Headers::withAuthorization(ApiKey::from('foo'));
            $queryParams = QueryParams::create();

            $request = $payload->toRequest($baseUri, $headers, $queryParams);

            if ($validateParams) {
                if (in_array($method, ['GET', 'DELETE'])) {
                    if ($request->getUri()->getQuery() !== http_build_query($params)) {
                        return false;
                    }
                } else {
                    if ($request->getBody()->getContents() !== json_encode($params)) {
                        return false;
                    }
                }
            }

            return $request->getMethod() === $method
                && $request->getUri()->getPath() === "/v1/$resource";
        })->andReturn($response);

    return new Client($transporter);
}

function mockContentClient(string $method, string $resource, array $params, string $response, bool $validateParams = true)
{
    return mockClient($method, $resource, $params, $response, 'requestContent', $validateParams);
}

function mockStreamClient(string $method, string $resource, array $params, ResponseInterface $response, bool $validateParams = true)
{
    return mockClient($method, $resource, $params, $response, 'requestStream', $validateParams);
}
