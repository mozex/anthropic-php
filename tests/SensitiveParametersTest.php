<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Factory;
use Anthropic\Platforms\Aws;
use Anthropic\Platforms\Bedrock;
use Anthropic\Platforms\BedrockMantle;
use Anthropic\Platforms\Foundry;
use Anthropic\Platforms\GoogleCloud;
use Anthropic\Platforms\Platform;
use Anthropic\Platforms\Vertex;
use Anthropic\Resources\SessionResources;
use Anthropic\Resources\Sessions;
use Anthropic\ValueObjects\Transporter\Headers;

/**
 * The frames of what the call throws, from the named method in: the ones above it are the caller's, this test's
 * closure among them. Arguments are kept for the call, as error trackers keep them.
 *
 * @return list<array<string, mixed>>
 */
function framesFrom(string $method, Closure $call): array
{
    $ignoreArgs = (string) ini_get('zend.exception_ignore_args');

    // php.ini-production leaves the arguments out, but Flare turns that off at runtime to collect them.
    ini_set('zend.exception_ignore_args', '0');

    try {
        $call();
    } catch (InvalidArgumentException $exception) {
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $trace = $exception->getTrace();
    $index = array_search($method, array_column($trace, 'function'), true);

    expect($index)->toBeInt();

    return array_slice($trace, 0, (int) $index + 1);
}

test('a config error keeps the credentials out of the trace', function (array $config) {
    $frames = framesFrom('withConfig', fn () => Anthropic::factory()->withConfig($config));

    expect(end($frames)['args'][0])->toBeInstanceOf(SensitiveParameterValue::class)
        ->and(traceHolds(array_column($frames, 'args'), 'sk-ant-api03-trace'))->toBeFalse();
})->with([
    'a timeout that isn\'t a number' => [['api_key' => 'sk-ant-api03-trace', 'timeout' => 'soon']],
    'a key that holds a line break' => [['api_key' => "sk-ant-api03-trace\nX-Injected: 1"]],
    'a header that holds a line break' => [['headers' => ['x-api-key' => "sk-ant-api03-trace\nX-Injected: 1"]]],
    'a key that isn\'t a string' => [['api_key' => ['sk-ant-api03-trace']]],
    'a header that isn\'t a string' => [['headers' => ['x-api-key' => 'sk-ant-api03-trace', 'X-Retries' => ['2']]]],
]);

test('a request options error keeps the credentials out of the trace', function (array $options) {
    $frames = framesFrom('withOptions', fn () => Anthropic::client('foo')->withOptions($options));

    expect(end($frames)['args'][0])->toBeInstanceOf(SensitiveParameterValue::class)
        ->and(traceHolds(array_column($frames, 'args'), 'sk-ant-oat01-trace'))->toBeFalse();
})->with([
    'a retry count that isn\'t a number' => [['headers' => ['Authorization' => 'Bearer sk-ant-oat01-trace'], 'max_retries' => 'many']],
    'a header that holds a line break' => [['headers' => ['Authorization' => "Bearer sk-ant-oat01-trace\nX-Injected: 1"]]],
    'headers that aren\'t an array' => [['headers' => 'Authorization: Bearer sk-ant-oat01-trace']],
    'a header that isn\'t a string' => [['headers' => ['Authorization' => ['Bearer sk-ant-oat01-trace']]]],
]);

test('a platform keeps a base URL, a region and a resource out of a trace, since each can hold a key by mistake', function (string $class) {
    $unmarked = [];

    foreach ((new ReflectionClass($class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            if (in_array($parameter->getName(), ['baseUrl', 'region', 'resource', 'url', 'name'], true) && $parameter->getAttributes(SensitiveParameter::class) === [] && ! in_array($method->getName(), ['absoluteUrl', 'route'], true)) {
                $unmarked[] = "{$method->getName()}(\${$parameter->getName()})";
            }
        }
    }

    expect($unmarked)->toBe([]);
})->with([Platform::class, Foundry::class, Aws::class, BedrockMantle::class, Bedrock::class, GoogleCloud::class, Vertex::class]);

test('a request that can\'t be encoded keeps a repository\'s token out of the trace', function (Closure $call) {
    $ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
    $exception = null;

    try {
        $call(Anthropic::client('foo')->sessions());
    } catch (JsonException $exception) {
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    // the last frame is this test's own closure being called
    $frames = array_filter($exception?->getTrace() ?? [], fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Anthropic\\') || $frame['function'] === 'json_encode');

    expect($exception)->toBeInstanceOf(JsonException::class)
        ->getMessage()->toContain('UTF-8')
        ->and($frames)->not->toBeEmpty()
        ->and(traceHolds(array_column($frames, 'args'), 'ghp_exampletoken'))->toBeFalse();
})->with([
    // text that isn't UTF-8 beside the token
    'a session' => [fn (Sessions $sessions) => $sessions->create(['agent' => 'agent_1', 'title' => "Caf\xE9", 'resources' => [['type' => 'github_repository', 'authorization_token' => 'ghp_exampletoken']]])],
    'a session with messages' => [fn (Sessions $sessions) => $sessions->create(['messages' => "Caf\xE9", 'resources' => [['authorization_token' => 'ghp_exampletoken']]])],
    'a repository' => [fn (Sessions $sessions) => $sessions->resources()->update('sesn_1', 'sesrsc_1', ['authorization_token' => "ghp_exampletoken\xE9"])],
]);

test('the methods that take a credential keep it out of a trace', function (string $class, string $method, int $position = 0) {
    expect((new ReflectionParameter([$class, $method], $position))->getAttributes(SensitiveParameter::class))->not->toBeEmpty();
})->with([
    [Anthropic::class, 'client'],
    [Factory::class, 'withApiKey'],
    [Factory::class, 'withAuthToken'],
    [Factory::class, 'withConfig'],
    [Factory::class, 'withHttpHeader', 1],
    [Headers::class, 'sendable'],
    [Client::class, 'withOptions'],
    // a repository's token rides in both
    [Sessions::class, 'create'],
    [SessionResources::class, 'update', 2],
]);
