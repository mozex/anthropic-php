<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Credentials\Unauthorized;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * Claude Models on Google Cloud (Anthropic managed): a workspace's requests go to
 * `https://claude.googleapis.com/v1/projects/{project}/locations/{location}/workspaces/{workspace}/invoke/v1`, the
 * organization's (`organizations/...`, `compliance/...`, `user_profiles`) to `.../claudeOrganization/invoke/v1`, and a
 * base URL of your own takes every route. Each request carries a Google access token (`Authorization: Bearer`), from the token
 * provider or, through the suggested `google/auth`, the given credentials or the application default ones; never an
 * API key, nor the `anthropic-workspace-id` header, since the workspace is in the URL (a request's own workspace, from
 * `withOptions()`, picks its route).
 */
class GoogleCloud extends Platform
{
    /**
     * The organization's routes, below the API root.
     */
    private const ORGANIZATION_ROUTES = '#^(?:organizations/|compliance/|user_profiles(?:/|$))#';

    private readonly string $baseUri;

    /**
     * The project's location URL, when the routes are this platform's to choose.
     */
    private readonly ?string $locationUri;

    /**
     * @var Closure(): mixed
     */
    private readonly Closure $token;

    /**
     * The `google/auth` token source, whose kept token a 401 replaces; null beside a token provider of yours.
     */
    private readonly ?GoogleAuth $auth;

    /**
     * @param  (Closure(): string)|null  $tokenProvider  a Google access token for each request; without one, `google/auth`
     * @param  object|null  $credentials  `google/auth` credentials (a `FetchAuthTokenInterface`), else the application default
     */
    public function __construct(
        ?string $project = null,
        ?string $location = null,
        private readonly ?string $workspaceId = null,
        #[SensitiveParameter] ?string $baseUrl = null,
        ?Closure $tokenProvider = null,
        ?object $credentials = null,
    ) {
        if ($tokenProvider !== null && $credentials !== null) {
            throw new InvalidArgumentException('Pass Claude Models on Google Cloud a token provider or Google credentials, not both.');
        }

        if ($tokenProvider === null) {
            $auth = new GoogleAuth($credentials);
            $this->token = $auth->token(...);
        } else {
            $auth = null;
            $this->token = $tokenProvider;
        }

        $this->auth = $auth;

        if (self::filled($baseUrl)) {
            $this->baseUri = self::root($baseUrl, 'Claude Models on Google Cloud').'/v1';
            $this->locationUri = null;

            return;
        }

        $project = self::filled($project) ? trim($project) : $auth?->projectId();

        if ($project === null) {
            throw new InvalidArgumentException('Pass Claude Models on Google Cloud its project, or set ANTHROPIC_GOOGLE_CLOUD_PROJECT.');
        }

        $this->locationUri = 'https://claude.googleapis.com/v1/projects/'.rawurlencode($project).'/locations/'.rawurlencode(self::filled($location) ? trim($location) : 'global');
        $this->baseUri = self::routeUri($this->locationUri, self::filled($workspaceId) ? trim($workspaceId) : null);
    }

    /**
     * Reads ANTHROPIC_GOOGLE_CLOUD_PROJECT (then GOOGLE_CLOUD_PROJECT), ANTHROPIC_GOOGLE_CLOUD_LOCATION,
     * ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID and ANTHROPIC_GOOGLE_CLOUD_BASE_URL, each unless given.
     *
     * @param  (Closure(): string)|null  $tokenProvider
     */
    public static function fromEnvironment(
        ?string $project = null,
        ?string $location = null,
        ?string $workspaceId = null,
        #[SensitiveParameter] ?string $baseUrl = null,
        ?Closure $tokenProvider = null,
        ?object $credentials = null,
    ): self {
        return new self(
            project: self::given($project, 'ANTHROPIC_GOOGLE_CLOUD_PROJECT', 'GOOGLE_CLOUD_PROJECT'),
            location: self::given($location, 'ANTHROPIC_GOOGLE_CLOUD_LOCATION'),
            workspaceId: self::given($workspaceId, 'ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID'),
            baseUrl: self::given($baseUrl, 'ANTHROPIC_GOOGLE_CLOUD_BASE_URL'),
            tokenProvider: $tokenProvider,
            credentials: $credentials,
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    /**
     * The workspace, read back by `settings()` and replaced by a request's own; the route carries it, never the header.
     */
    public function headers(): array
    {
        return $this->locationUri !== null && self::filled($this->workspaceId) ? ['anthropic-workspace-id' => trim($this->workspaceId)] : [];
    }

    public function middleware(): Closure
    {
        $basePath = (string) parse_url($this->baseUri, PHP_URL_PATH);
        $locationUri = $this->locationUri;
        $token = $this->token;
        $auth = $this->auth;

        return function (RequestInterface $request, Closure $next) use ($basePath, $locationUri, $token, $auth): ResponseInterface {
            $path = $request->getUri()->getPath();
            // the platform's workspace, or the request's own (withOptions())
            $workspace = trim($request->getHeaderLine('anthropic-workspace-id'));

            if ($locationUri === null && $workspace !== '') {
                throw new InvalidArgumentException('A base URL of your own takes every route of Claude Models on Google Cloud, so a request\'s workspace can\'t pick one.');
            }

            if ($locationUri !== null && str_starts_with($path, "{$basePath}/")) {
                $route = substr($path, strlen($basePath) + 1);
                $organization = preg_match(self::ORGANIZATION_ROUTES, $route) === 1;

                if (! $organization && $workspace === '') {
                    throw new InvalidArgumentException('Pass Claude Models on Google Cloud a workspace ID, or set ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID: only the organization\'s routes go without one.');
                }

                $routed = (string) parse_url(self::routeUri($locationUri, $organization ? null : $workspace), PHP_URL_PATH)."/{$route}";
                $request = $request->withUri($request->getUri()->withPath($routed));
            }

            $request = $request->withoutHeader('anthropic-workspace-id')->withoutHeader('x-api-key');
            /** @var Closure(RequestInterface): ResponseInterface $next */
            $send = fn (RequestInterface $request, Closure $token): ResponseInterface => $next(self::withBearerToken($request, $token, 'Claude Models on Google Cloud'));

            return $auth === null ? $send($request, $token) : Unauthorized::retryOnce(
                $request,
                $auth->token(...),
                fn (RequestInterface $request, string $fetched): ResponseInterface => $send($request, fn (): string => $fetched),
                $auth->renew(...),
            );
        };
    }

    /**
     * The API root of a workspace's routes, or of the organization's without one.
     */
    private static function routeUri(string $locationUri, ?string $workspaceId): string
    {
        return $workspaceId === null
            ? "{$locationUri}/claudeOrganization/invoke/v1"
            : "{$locationUri}/workspaces/".rawurlencode($workspaceId).'/invoke/v1';
    }
}
