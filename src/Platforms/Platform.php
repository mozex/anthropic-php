<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Where a client sends its requests other than Anthropic's own API: the platform's API root, the headers that
 * authenticate every request, and a step each request goes through last. `Factory::withPlatform()` applies it when the
 * client is built, in place of the factory's base URI, API key, auth token and workspace, so no first-party
 * credential reaches the platform's host.
 */
abstract class Platform
{
    /**
     * The API root the requests go to, `/v1` included.
     */
    abstract public function baseUri(): string;

    /**
     * The headers every request carries: the platform's credential, its workspace.
     *
     * @return array<string, string>
     */
    abstract public function headers(): array;

    /**
     * The step every request goes through after the caller's middleware, so it sees the request as it's sent (a fresh
     * token, a route, a refusal); null when the platform needs none.
     *
     * @return (Closure(RequestInterface, Closure(RequestInterface): ResponseInterface): ResponseInterface)|null
     */
    public function middleware(): ?Closure
    {
        return null;
    }

    /**
     * The request with `Authorization: Bearer` and the token the provider gives now, trimmed (a token read from a
     * command's output ends in a line break, which a header can't hold).
     *
     * @param  Closure(): mixed  $provider
     */
    protected static function withBearerToken(RequestInterface $request, Closure $provider, string $platform): RequestInterface
    {
        $token = $provider();

        if (! is_string($token) || trim($token) === '') {
            throw new InvalidArgumentException("The token provider for {$platform} gave no token.");
        }

        $token = trim($token);

        // A bearer token is visible ASCII; anything else would fail as a header, with the token in the message.
        if (preg_match('/[^!-~]/', $token) === 1) {
            throw new InvalidArgumentException("The token provider for {$platform} gave a token a header can't carry.");
        }

        return $request->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * @phpstan-assert-if-true =string $value
     */
    protected static function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
