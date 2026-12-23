<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use stdClass;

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

    /**
     * The value given, else the first of these environment variables that's set. A blank one is none, so a `config()`
     * value left empty doesn't hide the variable.
     */
    protected static function given(#[SensitiveParameter] ?string $value, string ...$variables): ?string
    {
        if (self::filled($value)) {
            return $value;
        }

        foreach ($variables as $variable) {
            $found = Environment::get($variable);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * A name that becomes a part of the platform's host (a resource, a region), trimmed: anything but letters, digits and
     * hyphens would send the credential to another host.
     */
    protected static function hostPart(#[SensitiveParameter] string $name, string $platform, string $what): string
    {
        $name = trim($name);

        if (preg_match('/^[A-Za-z0-9-]+$/D', $name) !== 1) {
            throw new InvalidArgumentException("Pass {$platform} the name of its {$what}, letters, digits and hyphens only: a URL goes in the base URL.");
        }

        return $name;
    }

    /**
     * A base URL of the caller's, trimmed, trailing slashes dropped. One with a query or a fragment is refused without
     * being shown (a query can hold a key), since the API's path would go inside it.
     */
    protected static function root(#[SensitiveParameter] string $url, string $platform): string
    {
        $url = rtrim(trim($url), '/');

        if (strpbrk($url, '?#') !== false) {
            throw new InvalidArgumentException("Pass {$platform} a base URL without a query or a fragment: the API's path goes at its end.");
        }

        return $url;
    }

    /**
     * A model's ID as a segment of the path, `@` and `:` as they are, as the official SDK sends them. `.` and `..` lead to
     * another endpoint, and so can one with a `;` after them or before anything else, since some servers drop a segment's
     * `;` and what follows.
     */
    protected static function modelSegment(mixed $model, string $platform): string
    {
        $model = is_string($model) ? trim($model) : '';

        if ($model === '') {
            throw new InvalidArgumentException("A request to {$platform} needs its `model`.");
        }

        if (in_array(explode(';', $model, 2)[0], ['', '.', '..'], true)) {
            throw new InvalidArgumentException("The model [{$model}] would send the request to {$platform} to another path.");
        }

        return str_replace(['%40', '%3A'], ['@', ':'], rawurlencode($model));
    }

    /**
     * A base URL as the client sends to it: `https://` in front when it names no scheme, as `BaseUri` adds it, so a
     * platform reads the same path the request has. Trailing slashes dropped.
     */
    protected static function absoluteUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');

        return str_contains($url, '://') ? $url : "https://{$url}";
    }

    /**
     * The request's path below the platform's root (`messages`, `messages/count_tokens`), or null when it isn't below
     * it (a caller's middleware sent it elsewhere).
     */
    protected static function route(RequestInterface $request, string $baseUri): ?string
    {
        $basePath = rtrim((string) parse_url(self::absoluteUrl($baseUri), PHP_URL_PATH), '/');
        $path = $request->getUri()->getPath();

        return str_starts_with($path, "{$basePath}/") ? substr($path, strlen($basePath) + 1) : null;
    }

    /**
     * The request's JSON body with its objects kept as objects, so `{}` is sent back as `{}`.
     */
    protected static function jsonBody(RequestInterface $request): stdClass
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $decoded = json_decode((string) $body, flags: JSON_THROW_ON_ERROR);

        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException('A request to the platform needs a JSON object body.');
        }

        return $decoded;
    }

    /**
     * The request with the body encoded as the transporter encodes it.
     */
    protected static function withJsonBody(RequestInterface $request, stdClass $body): RequestInterface
    {
        return $request
            ->withBody((new Psr17Factory)->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)))
            ->withoutHeader('Content-Length');
    }

    /**
     * The URI without the `beta` query parameter the official SDKs' beta calls add, which the platforms that rewrite a
     * request don't take; any other query is left exactly as it was.
     */
    protected static function withoutBetaQuery(UriInterface $uri): UriInterface
    {
        $parts = array_filter(explode('&', $uri->getQuery()), fn (string $part): bool => $part !== '' && explode('=', $part, 2)[0] !== 'beta');

        return $uri->withQuery(implode('&', $parts));
    }

    /**
     * The body's `anthropic_version`: the request's `anthropic-version` when it was set to another than the default
     * (the platforms take `2026-10-21`), else the platform's own.
     */
    protected static function bodyVersion(RequestInterface $request, string $platformVersion): string
    {
        $version = trim($request->getHeaderLine('anthropic-version'));

        return $version === '' || $version === '2023-06-01' ? $platformVersion : $version;
    }

    /**
     * The API's answer to a request it can't thread, given here without sending it, so a thread built to go on
     * unthreaded (the tool runner's) does, and any other says why.
     */
    protected static function threadsUnsupported(string $platform): ResponseInterface
    {
        $error = ['type' => 'error', 'error' => [
            'type' => 'invalid_request_error',
            'message' => "Message threads are not available on {$platform}.",
            'details' => ['error_code' => 'thread_unsupported_request'],
        ]];

        $factory = new Psr17Factory;

        return $factory->createResponse(400)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream(json_encode($error, JSON_THROW_ON_ERROR)));
    }
}
