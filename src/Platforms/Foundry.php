<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * Claude in Microsoft Foundry: `https://{resource}.services.ai.azure.com/anthropic/v1`, or a base URL of your own, with
 * the resource's Azure API key (`x-api-key`), a Microsoft Entra ID token (`Authorization: Bearer`), or a provider asked
 * for that token on every request (Entra ID tokens expire within the hour). A request's `model` is the deployment's
 * name, and responses carry Azure's `apim-request-id` beside Anthropic's `request-id`.
 */
class Foundry extends Platform
{
    private readonly string $baseUri;

    /**
     * @var (Closure(): mixed)|null
     */
    private readonly ?Closure $tokenProvider;

    /**
     * @param  (Closure(): string)|null  $tokenProvider  an Entra ID token for each request
     */
    public function __construct(
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        #[SensitiveParameter] private readonly ?string $authToken = null,
        #[SensitiveParameter] ?string $resource = null,
        #[SensitiveParameter] ?string $baseUrl = null,
        ?Closure $tokenProvider = null,
    ) {
        $credentials = count(array_filter([self::filled($apiKey), self::filled($authToken), $tokenProvider !== null]));

        if ($credentials > 1) {
            throw new InvalidArgumentException('Pass Foundry one of an API key, an auth token or a token provider, not several.');
        }

        if ($credentials === 0) {
            throw new InvalidArgumentException('Pass Foundry an API key, an auth token or a token provider, or set ANTHROPIC_FOUNDRY_API_KEY.');
        }

        $this->tokenProvider = $tokenProvider;
        $this->baseUri = self::baseUriFor($resource, $baseUrl);
    }

    /**
     * Reads ANTHROPIC_FOUNDRY_API_KEY (unless a token provider is given), and ANTHROPIC_FOUNDRY_RESOURCE or
     * ANTHROPIC_FOUNDRY_BASE_URL unless given.
     *
     * @param  (Closure(): string)|null  $tokenProvider
     */
    public static function fromEnvironment(#[SensitiveParameter] ?string $resource = null, #[SensitiveParameter] ?string $baseUrl = null, ?Closure $tokenProvider = null): self
    {
        $given = self::filled($resource) || self::filled($baseUrl);

        return new self(
            apiKey: $tokenProvider === null ? Environment::get('ANTHROPIC_FOUNDRY_API_KEY') : null,
            resource: $given ? $resource : Environment::get('ANTHROPIC_FOUNDRY_RESOURCE'),
            baseUrl: $given ? $baseUrl : Environment::get('ANTHROPIC_FOUNDRY_BASE_URL'),
            tokenProvider: $tokenProvider,
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function headers(): array
    {
        if (self::filled($this->apiKey)) {
            return ['x-api-key' => trim($this->apiKey)];
        }

        return self::filled($this->authToken) ? ['Authorization' => 'Bearer '.trim($this->authToken)] : [];
    }

    /**
     * Removes the credential header the platform doesn't send, so a request's own (`withOptions()`'s `headers`) can't
     * carry an Anthropic key here, and sets the provider's token on every request.
     */
    public function middleware(): Closure
    {
        $provider = $this->tokenProvider;
        $unused = self::filled($this->apiKey) ? 'Authorization' : 'x-api-key';

        return function (RequestInterface $request, Closure $next) use ($provider, $unused): ResponseInterface {
            $request = $request->withoutHeader($unused);

            /** @var Closure(RequestInterface): ResponseInterface $next */
            return $next($provider === null ? $request : self::withBearerToken($request, $provider, 'Foundry'));
        };
    }

    /**
     * The resource's URL, or the one given with any `/v1` or `/v1/messages` at its end dropped, then `/v1`.
     */
    private static function baseUriFor(#[SensitiveParameter] ?string $resource, #[SensitiveParameter] ?string $baseUrl): string
    {
        if (self::filled($resource) && self::filled($baseUrl)) {
            throw new InvalidArgumentException('Pass Foundry a resource or a base URL, not both.');
        }

        if (self::filled($resource)) {
            return 'https://'.self::hostPart($resource, 'Foundry', 'resource').'.services.ai.azure.com/anthropic/v1';
        }

        if (! self::filled($baseUrl)) {
            throw new InvalidArgumentException('Pass Foundry a resource or a base URL, or set ANTHROPIC_FOUNDRY_RESOURCE.');
        }

        $baseUrl = self::root($baseUrl, 'Foundry');

        foreach (['/v1/messages', '/v1'] as $suffix) {
            if (str_ends_with($baseUrl, $suffix)) {
                $baseUrl = substr($baseUrl, 0, -strlen($suffix));

                break;
            }
        }

        return $baseUrl.'/v1';
    }
}
