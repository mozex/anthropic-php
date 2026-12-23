<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\UnsafeFileException;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * OAuth credentials for Anthropic's API, set on the factory with `withCredentials()`: a token provider kept behind a
 * `TokenCache`, the headers a profile adds (its workspace) and the base URL it names. Each attempt carries a token
 * fetched then, as `Authorization: Bearer` with the `oauth-2025-04-20` beta; after a 401 the
 * request is sent once more with another, when there is one.
 */
class Credentials
{
    private const BETA = 'oauth-2025-04-20';

    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        private readonly TokenCache $provider,
        private readonly array $headers = [],
        private readonly ?string $baseUrl = null,
    ) {}

    /**
     * Credentials from a token provider, kept behind a `TokenCache` unless it is one.
     *
     * @param  array<string, string>  $headers
     */
    public static function token(TokenProviderContract $provider, array $headers = [], ?string $baseUrl = null): self
    {
        return new self($provider instanceof TokenCache ? $provider : new TokenCache($provider), $headers, $baseUrl);
    }

    /**
     * Workload identity federation: the identity token exchanged for a short-lived Anthropic token.
     *
     * @param  (Closure(): string)|null  $identityTokenProvider
     */
    public static function workloadIdentity(
        string $federationRuleId,
        string $organizationId,
        ?string $serviceAccountId = null,
        ?string $identityTokenFile = null,
        #[SensitiveParameter] ?string $identityToken = null,
        ?Closure $identityTokenProvider = null,
        ?string $workspaceId = null,
        #[SensitiveParameter] string $baseUrl = 'https://api.anthropic.com',
        ?ClientInterface $httpClient = null,
    ): self {
        return self::token(new WorkloadIdentity($federationRuleId, $organizationId, $serviceAccountId, $identityTokenFile, $identityToken, $identityTokenProvider, $workspaceId, $baseUrl, $httpClient));
    }

    /**
     * A profile's credentials: the one named, else `ANTHROPIC_PROFILE`'s, else the active one. Null when the active
     * profile has none; a profile named here or by `ANTHROPIC_PROFILE` that has none throws, as the SDKs do.
     */
    public static function fromProfile(?string $profile = null, ?string $configDirectory = null, ?ClientInterface $httpClient = null): ?self
    {
        $named = $profile ?? Environment::get('ANTHROPIC_PROFILE');
        $credentials = Profiles::resolve($named, $configDirectory, $httpClient);

        if ($credentials === null && $named !== null) {
            throw new InvalidArgumentException("The profile {$named} is missing or holds no credentials this client reads: check its config and credentials files.");
        }

        return $credentials;
    }

    /**
     * The credentials the environment names, after an API key and an auth token (which `Anthropic::fromEnvironment()`
     * reads first): the profile `ANTHROPIC_PROFILE` names, then the federation variables (the rule, the organization and
     * an identity token, with the service account and the workspace when they're set), then the active profile on disk;
     * null when none has any.
     */
    public static function fromEnvironment(?ClientInterface $httpClient = null): ?self
    {
        if (Environment::get('ANTHROPIC_PROFILE') !== null) {
            return self::fromProfile(httpClient: $httpClient);
        }

        $rule = Environment::get('ANTHROPIC_FEDERATION_RULE_ID');
        $organization = Environment::get('ANTHROPIC_ORGANIZATION_ID');
        $file = Environment::get('ANTHROPIC_IDENTITY_TOKEN_FILE');
        $token = Environment::get('ANTHROPIC_IDENTITY_TOKEN');

        if ($rule !== null && $organization !== null && ($file !== null || $token !== null)) {
            return self::workloadIdentity($rule, $organization, Environment::get('ANTHROPIC_SERVICE_ACCOUNT_ID'), $file, $file === null ? $token : null, workspaceId: Environment::get('ANTHROPIC_WORKSPACE_ID'), httpClient: $httpClient);
        }

        try {
            return Profiles::resolve(null, null, $httpClient);
        } catch (UnsafeFileException $exception) {
            // a profile that's there and can't be trusted is never passed over quietly
            throw $exception;
        } catch (Throwable $exception) {
            // the active profile is a convenience: its absence is no error unless a config directory was named
            if (Environment::get('ANTHROPIC_CONFIG_DIR') !== null) {
                throw $exception;
            }

            return null;
        }
    }

    public function provider(): TokenCache
    {
        return $this->provider;
    }

    /**
     * The headers every request carries (a profile's workspace).
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * The profile's base URL, as `withBaseUrl()` takes one (without `/v1`); null when it names none.
     */
    public function baseUrl(): ?string
    {
        return $this->baseUrl;
    }

    /**
     * The step every attempt goes through last: a token fetched now, and one resend with another after a 401.
     *
     * @return Closure(RequestInterface, Closure(RequestInterface): ResponseInterface): ResponseInterface
     */
    public function middleware(): Closure
    {
        $provider = $this->provider;

        return function (RequestInterface $request, Closure $next) use ($provider): ResponseInterface {
            /** @var Closure(RequestInterface): ResponseInterface $next */
            return Unauthorized::retryOnce(
                $request,
                fn (): AccessToken => self::fetch($provider),
                fn (RequestInterface $request, AccessToken $token): ResponseInterface => $next(self::authorize($request, $token)),
                $provider->renew(...),
            );
        };
    }

    /**
     * The provider's token, when a header can carry it: a bearer token is visible ASCII, and anything else would fail as a
     * header, with the token in the message. One that can't isn't kept for the next request.
     */
    private static function fetch(TokenCache $provider): AccessToken
    {
        $token = $provider->fetchToken();
        $value = trim($token->token());

        if ($value === '' || preg_match('/[^!-~]/', $value) === 1) {
            $provider->invalidate();

            throw new InvalidArgumentException('The token provider gave a token a header can\'t carry.');
        }

        return $token;
    }

    /**
     * The request with the token as a bearer, the OAuth beta among its betas once, and no API key beside them.
     */
    private static function authorize(RequestInterface $request, AccessToken $token): RequestInterface
    {
        $betas = array_values(array_filter(array_map(trim(...), explode(',', $request->getHeaderLine('anthropic-beta'))), fn (string $beta): bool => $beta !== ''));

        if (! in_array(self::BETA, $betas, true)) {
            $betas[] = self::BETA;
        }

        return $request
            ->withoutHeader('x-api-key')
            ->withHeader('Authorization', 'Bearer '.trim($token->token()))
            ->withHeader('anthropic-beta', implode(',', $betas));
    }
}
