<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Credentials\Unauthorized;
use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Claude Models on Google Cloud (Google managed, formerly Vertex AI): Google's Agent Platform endpoint for the region
 * (`https://aiplatform.googleapis.com/v1` for `global`, the `us` and `eu` multi-region hosts, else
 * `https://{region}-aiplatform.googleapis.com/v1`), or a base URL of your own, with a Google access token on each
 * request (`Authorization: Bearer`) from the token provider or, through the suggested `google/auth`, the given or the
 * application default credentials. Only Messages and token counting go: the model moves into the path
 * (`publishers/anthropic/models/{model}:rawPredict`, `:streamRawPredict` for a stream) and `anthropic_version` into
 * the body. Vertex doesn't thread messages, so a threaded request gets the API's `thread_unsupported_request` without
 * being sent.
 */
class Vertex extends Platform
{
    /**
     * The body's version for Vertex, when no other API version is set (the page's own).
     */
    public const VERSION = 'vertex-2023-10-16';

    private readonly string $baseUri;

    /**
     * The models' path below the root: `projects/{project}/locations/{region}/publishers/anthropic/models`.
     */
    private readonly string $models;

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
        ?string $region = null,
        ?string $project = null,
        ?string $baseUrl = null,
        ?Closure $tokenProvider = null,
        ?object $credentials = null,
    ) {
        if (! self::filled($region)) {
            throw new InvalidArgumentException('Pass Claude Models on Google Cloud (Google managed) its region, or set CLOUD_ML_REGION.');
        }

        if ($tokenProvider !== null && $credentials !== null) {
            throw new InvalidArgumentException('Pass Claude Models on Google Cloud (Google managed) a token provider or Google credentials, not both.');
        }

        $region = trim($region);

        if ($tokenProvider === null) {
            $auth = new GoogleAuth($credentials);
            $this->token = $auth->token(...);
        } else {
            $auth = null;
            $this->token = $tokenProvider;
        }

        $this->auth = $auth;

        $project = self::filled($project) ? trim($project) : $auth?->projectId();

        if ($project === null) {
            throw new InvalidArgumentException('Pass Claude Models on Google Cloud (Google managed) its project, or set GOOGLE_CLOUD_PROJECT.');
        }

        $this->baseUri = self::filled($baseUrl) ? self::absoluteUrl($baseUrl) : match ($region) {
            'global' => 'https://aiplatform.googleapis.com/v1',
            'us', 'eu' => "https://aiplatform.{$region}.rep.googleapis.com/v1",
            default => "https://{$region}-aiplatform.googleapis.com/v1",
        };
        $this->models = 'projects/'.rawurlencode($project).'/locations/'.rawurlencode($region).'/publishers/anthropic/models';
    }

    /**
     * Reads CLOUD_ML_REGION, GOOGLE_CLOUD_PROJECT (then GCLOUD_PROJECT and GOOGLE_CLOUD_PROJECT_ID) and
     * ANTHROPIC_VERTEX_BASE_URL, each unless given.
     *
     * @param  (Closure(): string)|null  $tokenProvider
     */
    public static function fromEnvironment(
        ?string $region = null,
        ?string $project = null,
        ?string $baseUrl = null,
        ?Closure $tokenProvider = null,
        ?object $credentials = null,
    ): self {
        return new self(
            region: $region ?? Environment::get('CLOUD_ML_REGION'),
            project: $project ?? Environment::get('GOOGLE_CLOUD_PROJECT') ?? Environment::get('GCLOUD_PROJECT') ?? Environment::get('GOOGLE_CLOUD_PROJECT_ID'),
            baseUrl: $baseUrl ?? Environment::get('ANTHROPIC_VERTEX_BASE_URL'),
            tokenProvider: $tokenProvider,
            credentials: $credentials,
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function headers(): array
    {
        return [];
    }

    public function middleware(): Closure
    {
        $baseUri = $this->baseUri;
        $models = rtrim((string) parse_url($baseUri, PHP_URL_PATH), '/')."/{$this->models}";
        $token = $this->token;
        $auth = $this->auth;

        return function (RequestInterface $request, Closure $next) use ($baseUri, $models, $token, $auth): ResponseInterface {
            $route = self::route($request, $baseUri);
            $countTokens = $route === 'messages/count_tokens';

            if ($route !== null && $route !== 'messages' && ! $countTokens) {
                throw new InvalidArgumentException("Claude Models on Google Cloud (Google managed) serves Messages and token counting only, so {$route} can't go: use a client of the Claude API for it.");
            }

            if ($route !== null) {
                $body = self::jsonBody($request);

                if (isset($body->thread)) {
                    return self::threadsUnsupported('Claude Models on Google Cloud (Google managed)');
                }

                // a `thread: null` is no thread, and the platform takes no key it doesn't know
                unset($body->thread);

                $request = self::rawPredict($request, $body, $models, $countTokens);
            }

            $request = $request->withoutHeader('x-api-key');
            /** @var Closure(RequestInterface): ResponseInterface $next */
            $send = fn (RequestInterface $request, Closure $token): ResponseInterface => $next(self::withBearerToken($request, $token, 'Claude Models on Google Cloud (Google managed)'));

            return $auth === null ? $send($request, $token) : Unauthorized::retryOnce(
                $request,
                $auth->token(...),
                fn (RequestInterface $request, string $fetched): ResponseInterface => $send($request, fn (): string => $fetched),
                $auth->renew(...),
            );
        };
    }

    /**
     * A Messages request as `rawPredict` takes it.
     */
    private static function rawPredict(RequestInterface $request, stdClass $body, string $models, bool $countTokens): RequestInterface
    {
        $body->anthropic_version ??= self::bodyVersion($request, self::VERSION);

        if ($countTokens) {
            // token counting names its model in the body, as the official SDK sends it
            $path = "{$models}/count-tokens:rawPredict";
        } else {
            $model = $body->model ?? null;

            if (! is_string($model) || trim($model) === '') {
                throw new InvalidArgumentException('A request to Claude Models on Google Cloud (Google managed) needs its `model`.');
            }

            unset($body->model);
            // `@` and `:` stay as they are in a model ID (`claude-opus-4-1@20250805`), as the official SDK sends them
            $model = str_replace(['%40', '%3A'], ['@', ':'], rawurlencode(trim($model)));
            // any truthy `stream`, as Bedrock reads it
            $path = "{$models}/{$model}:".((bool) ($body->stream ?? false) ? 'streamRawPredict' : 'rawPredict');
        }

        $request = $request
            ->withUri(self::withoutBetaQuery($request->getUri()->withPath($path)))
            ->withoutHeader('anthropic-version')
            ->withoutHeader('anthropic-workspace-id');

        return self::withJsonBody($request, $body);
    }
}
