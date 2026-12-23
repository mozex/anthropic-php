<?php

declare(strict_types=1);

use Anthropic\Contracts\TransporterContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Resources\Models;
use Anthropic\Resources\Raw;
use Anthropic\Tools\Sessions\SessionToolRunner;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;

/**
 * Every public method of every resource that takes an ID, once per ID it takes: `[class, method, parameter]`.
 *
 * @return array<string, array{class-string, string, string}>
 */
function resourceIds(): array
{
    $ids = [];
    $root = dirname(__DIR__, 2).'/src/Resources';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'Anthropic\\Resources\\'.str_replace(['/', '\\'], '\\', substr($file->getPathname(), strlen($root) + 1, -4));

        // a raw request's path is the caller's own
        if (! class_exists($class) || $class === Raw::class) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->isStatic() || $method->isConstructor() ? [] : $method->getParameters() as $parameter) {
                // finish()'s call is named in the body
                if ($parameter->getName() !== 'callId' && preg_match('/\bstring\b/', (string) $parameter->getType()) === 1) {
                    $ids[substr($class, 20)."::{$method->getName()}(\${$parameter->getName()})"] = [$class, $method->getName(), $parameter->getName()];
                }
            }
        }
    }

    return $ids;
}

/**
 * The address a call with one ID set sends its request to, the others being `id_1`.
 */
function sentTo(string $class, string $method, string $parameter, string $id): string
{
    $sent = null;
    $capture = function (Payload $payload) use (&$sent): never {
        $sent = (string) $payload->toRequest(BaseUri::from('api.anthropic.com/v1'), Headers::create(), QueryParams::create())->getUri();

        throw new LogicException('sent');
    };

    $transporter = Mockery::mock(TransporterContract::class);
    foreach (['requestObject', 'requestContent', 'requestStream'] as $request) {
        $transporter->shouldReceive($request)->andReturnUsing($capture);
    }

    $arguments = [];
    foreach ((new ReflectionMethod($class, $method))->getParameters() as $argument) {
        $arguments[$argument->getName()] = match (true) {
            $argument->getName() === $parameter => $id,
            preg_match('/\bstring\b/', (string) $argument->getType()) === 1 => 'id_1',
            $argument->isDefaultValueAvailable() => $argument->getDefaultValue(),
            default => [],
        };
    }

    try {
        $result = (new $class($transporter))->{$method}(...$arguments);
        $result instanceof Generator && $result->current();
        $result instanceof SessionToolRunner && $result->runWaiting();
    } catch (LogicException $exception) {
        if ($exception->getMessage() !== 'sent') {
            throw $exception;
        }
    }

    return $sent ?? throw new LogicException("{$class}::{$method}() sent nothing");
}

test('every resource method that takes an ID is found', function () {
    expect(count(resourceIds()))->toBeGreaterThan(60)
        ->and(resourceIds())->toHaveKeys(['Files::delete($fileId)', 'Organization\WorkspaceMembers::remove($userId)', 'Batches::wait($id)', 'SkillVersions::iterate($skillId)']);
});

test('an ID stays one segment of the path in every request', function (string $class, string $method, string $parameter) {
    $id = 'x/../../users/user_1?a=b#c';

    expect(sentTo($class, $method, $parameter, $id))
        ->toContain('/'.rawurlencode($id))
        ->not->toContain('../')
        ->and(sentTo($class, $method, $parameter, 'id_2'))->toMatch('#/id_2(/|$)#');
})->with(array_filter(resourceIds(), fn (array $id): bool => $id[0] !== Models::class));

test('an ID that leads to another endpoint throws before anything is sent', function (string $class, string $method, string $parameter) {
    foreach (['', '.', '..'] as $id) {
        expect(fn () => sentTo($class, $method, $parameter, $id))->toThrow(InvalidArgumentException::class, "An ID can't be [{$id}]");
    }
})->with(resourceIds());

test('a model name keeps the slashes a gateway gives it, and leads nowhere else', function () {
    expect(sentTo(Models::class, 'retrieve', 'model', 'anthropic/claude-opus-5-6'))->toBe('https://api.anthropic.com/v1/models/anthropic/claude-opus-5-6')
        ->and(sentTo(Models::class, 'retrieve', 'model', 'a?b#c'))->toBe('https://api.anthropic.com/v1/models/a%3Fb%23c')
        ->and(fn () => sentTo(Models::class, 'retrieve', 'model', 'x/../../files/file_1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => sentTo(Models::class, 'retrieve', 'model', 'anthropic/'))->toThrow(InvalidArgumentException::class);
});
