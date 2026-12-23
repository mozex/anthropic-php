<?php

declare(strict_types=1);

namespace Anthropic;

use Anthropic\Credentials\Credentials;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Middleware\RefusalFallbackMiddleware;
use Anthropic\Platforms\Platform;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse;
use Anthropic\Resumption\AutoResume;
use Anthropic\Resumption\PausedTurn;
use Anthropic\Transporters\HttpTransporter;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\QueryParams;
use Closure;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\NetworkException;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\HttpClient\Psr18Client;

class Factory
{
    /**
     * The keys withConfig() takes.
     */
    private const CONFIG_KEYS = ['api_key', 'auth_token', 'workspace_id', 'api_version', 'base_url', 'base_uri', 'betas', 'timeout', 'connect_timeout', 'max_retries', 'max_resumes', 'middleware', 'http_client', 'headers'];

    /**
     * The API key for the requests.
     */
    private ?string $apiKey = null;

    /**
     * The bearer token for the requests, such as a Workload Identity Federation access token.
     */
    private ?string $authToken = null;

    /**
     * The API version for the requests.
     */
    private ?string $apiVersion = null;

    /**
     * The timeouts, in seconds, of the HTTP client the factory builds.
     */
    private int|float|null $timeout = null;

    private int|float|null $connectTimeout = null;

    private int $maxRetries = 0;

    private ?AutoResume $autoResume = null;

    /**
     * Whether a middleware falls back on refusals itself, which can't be combined with resuming.
     */
    private bool $fallsBackOnRefusals = false;

    /**
     * @var list<Closure(RequestInterface, Closure(RequestInterface): ResponseInterface): ResponseInterface>
     */
    private array $middleware = [];

    private ?LoggerInterface $logger = null;

    /**
     * @var (Closure(int): void)|null
     */
    private ?Closure $retrySleep = null;

    /**
     * The HTTP client for the requests.
     */
    private ?ClientInterface $httpClient = null;

    /**
     * The base URI for the requests.
     */
    private ?string $baseUri = null;

    /**
     * The HTTP headers for the requests.
     *
     * @var array<string, string>
     */
    private array $headers = [];

    /**
     * The query parameters for the requests.
     *
     * @var array<string, string|int>
     */
    private array $queryParams = [];

    private ?Closure $streamHandler = null;

    private ?Closure $streamCompletionHandler = null;

    /**
     * The OAuth credentials the requests authenticate with, in place of a key or a token.
     */
    private ?Credentials $credentials = null;

    /**
     * The platform the requests go to, in place of Anthropic's own API.
     */
    private ?Platform $platform = null;

    /**
     * Sets the API key for the requests.
     */
    public function withApiKey(#[SensitiveParameter] string $apiKey): self
    {
        $this->apiKey = Headers::sendable(trim($apiKey), 'The API key');

        return $this;
    }

    /**
     * Sets a bearer token sent as `Authorization: Bearer <token>`, such as an access token from
     * Workload Identity Federation. With an API key set too, both headers are sent; a blank token sends none.
     */
    public function withAuthToken(#[SensitiveParameter] string $authToken): self
    {
        $this->authToken = Headers::sendable(trim($authToken), 'The auth token');

        return $this;
    }

    /**
     * Sets the workspace the requests run in, sent as the anthropic-workspace-id header.
     * Required with an API key that isn't scoped to one workspace.
     */
    public function withWorkspaceId(string $workspaceId): self
    {
        $workspaceId = trim($workspaceId);

        // The API rejects an empty header, so a blank value sends none, as the other setters do.
        if ($workspaceId === '') {
            return $this;
        }

        return $this->withHttpHeader('anthropic-workspace-id', $workspaceId);
    }

    /**
     * Sets the API version sent in the anthropic-version header.
     * If no version is provided the factory will use 2023-06-01.
     */
    public function withApiVersion(string $apiVersion): self
    {
        $this->apiVersion = trim($apiVersion);

        return $this;
    }

    /**
     * Sets the HTTP client for the requests.
     * If no client is provided the factory will try to find one using PSR-18 HTTP Client Discovery.
     */
    public function withHttpClient(ClientInterface $client): self
    {
        $this->httpClient = $client;

        return $this;
    }

    /**
     * Sets the stream handler for the requests. Not required when using Guzzle.
     */
    public function withStreamHandler(Closure $streamHandler): self
    {
        $this->streamHandler = $streamHandler;

        return $this;
    }

    /**
     * Sets the base URI for the requests, the full API root including any version path (api.anthropic.com/v1).
     * If no URI is provided the factory will use the default Anthropic API URI.
     */
    public function withBaseUri(string $baseUri): self
    {
        $this->baseUri = $baseUri;

        return $this;
    }

    /**
     * Sets the base URL the way the official SDKs read ANTHROPIC_BASE_URL: the URL without the API's /v1,
     * which is added unless the URL already ends in it. A blank value keeps the default.
     */
    public function withBaseUrl(string $baseUrl): self
    {
        $root = self::apiRoot($baseUrl);

        if ($root === null) {
            return $this;
        }

        return $this->withBaseUri($root);
    }

    /**
     * Sets the total timeout, in seconds, of the Guzzle client the factory builds.
     * A client passed to withHttpClient() keeps its own settings, so the factory throws then.
     */
    public function withTimeout(int|float $seconds): self
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('withTimeout() takes 0 or more seconds.');
        }

        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Sets the connection timeout, in seconds, of the Guzzle client the factory builds.
     * A client passed to withHttpClient() keeps its own settings, so the factory throws then.
     */
    public function withConnectTimeout(int|float $seconds): self
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('withConnectTimeout() takes 0 or more seconds.');
        }

        $this->connectTimeout = $seconds;

        return $this;
    }

    /**
     * Sets how many times a failed request is sent again: connection failures and timeouts, a RetryableException
     * from a middleware, and the statuses worth retrying (408, 409, 429, 5xx, or what `x-should-retry` says), but
     * never an error that says the request was carried out (`workspace_created_incomplete`). Defaults to 0; 2 is what the official SDKs use.
     */
    public function withMaxRetries(int $retries): self
    {
        if ($retries < 0) {
            throw new InvalidArgumentException('withMaxRetries() takes 0 or more.');
        }

        $this->maxRetries = $retries;

        return $this;
    }

    /**
     * Finishes the Messages turns that stop early (Resumable Messages, beta): when a response stops at `max_tokens`, at
     * the server timeout or with `pause_turn`, and the API gives a token to resume it, the client sends the request that
     * carries it on, and the call gives one reply, streamed or not, with the usage of every request. The API bills each
     * of them, so it takes a limit: the most times one turn is resumed, a check asked before each resume, or both. A turn
     * that reaches it, or gets no token, comes back as it is.
     *
     * A resuming request has the client's own retries (`withMaxRetries()`); one that fails for good throws its error, and
     * the turn is lost: the check sees each paused turn before that, so it can save it. `max_tokens` and the timeouts are
     * each request's. It leaves out one call with `resumption: ['type' => 'disabled']`, a request whose
     * `thread` you set yourself (a message thread's turns and a tool runner's are resumed), token counts and batches, and
     * can't be combined with `RefusalFallbackMiddleware`.
     *
     * @param  (callable(PausedTurn): bool)|null  $shouldResume
     */
    public function withAutoResume(?int $maxResumes = null, ?callable $shouldResume = null): self
    {
        $this->autoResume = new AutoResume($maxResumes, $shouldResume === null ? null : $shouldResume(...));

        return $this;
    }

    /**
     * Authenticates with OAuth credentials rather than a key or a token: workload identity federation, a profile, or a
     * token provider of your own (`Credentials::workloadIdentity()`, `fromProfile()`, `fromEnvironment()`, `token()`).
     * Each attempt fetches its token then, and a 401 is sent once more with another, when there is one. A key or a token
     * beside them throws when the client is built; a platform replaces them.
     */
    public function withCredentials(Credentials $credentials): self
    {
        $this->credentials = $credentials;

        return $this;
    }

    /**
     * Sends the requests to a platform other than Anthropic's own API: Microsoft Foundry, Claude Platform on AWS, Amazon
     * Bedrock (its Messages endpoint or InvokeModel) or Claude Models on Google Cloud (Anthropic or Google managed). Its
     * API root, credential and workspace replace the factory's base URI, API key, auth token and workspace, whenever they
     * were set, so no first-party credential reaches its host; its request step runs after every middleware of yours.
     */
    public function withPlatform(Platform $platform): self
    {
        $this->platform = $platform;

        return $this;
    }

    /**
     * Adds a middleware run around every HTTP attempt: `fn (RequestInterface $request, Closure $next): ResponseInterface`,
     * or an invokable object of that shape. The first one added runs outermost; throw a RetryableException to have
     * the request sent again.
     *
     * @param  callable(RequestInterface, Closure(RequestInterface): ResponseInterface): ResponseInterface  $middleware
     */
    public function withMiddleware(callable $middleware): self
    {
        $this->middleware[] = $middleware(...);
        $this->fallsBackOnRefusals = $this->fallsBackOnRefusals || $middleware instanceof RefusalFallbackMiddleware;

        return $this;
    }

    /**
     * Logs each attempt and its response (method, URL, status, request ID, duration, retries), never a body or a header.
     */
    public function withLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Calls the handler at most once for each Messages stream, when it ends, fails or is dropped, with the stream: its
     * `usage()`, `model()`, `completed()`, `durationMs()` and `meta()`. A stream never read reports when it's dropped,
     * with no usage; a fatal error skips it.
     *
     * @param  Closure(StreamResponse<CreateStreamedResponse>): void  $handler
     */
    public function withStreamCompletionHandler(Closure $handler): self
    {
        $this->streamCompletionHandler = $handler;

        return $this;
    }

    /**
     * Replaces the wait between retries, which gets the delay in milliseconds, so a test doesn't sleep.
     *
     * @param  Closure(int): void  $sleep
     */
    public function withRetrySleep(Closure $sleep): self
    {
        $this->retrySleep = $sleep;

        return $this;
    }

    /**
     * Adds a custom HTTP header to the requests.
     */
    public function withHttpHeader(string $name, #[SensitiveParameter] string $value): self
    {
        $this->headers[$name] = Headers::sendable($value, "The [{$name}] header");

        return $this;
    }

    /**
     * Adds a custom query parameter to the request url.
     */
    public function withQueryParam(string $name, string $value): self
    {
        $this->queryParams[$name] = $value;

        return $this;
    }

    /**
     * Applies a configuration array, as a framework's config file holds one: `api_key`, `auth_token` (used only
     * without a key: one credential, as in the official SDKs), `workspace_id`, `api_version`, `base_url` (the official
     * SDKs' `ANTHROPIC_BASE_URL`, without `/v1`) or `base_uri` (the full API root), `betas` (a list or a comma-separated
     * string, sent as `anthropic-beta`), `timeout` and `connect_timeout` (seconds), `max_retries`, `max_resumes` (the
     * limit of `withAutoResume()`), `middleware` (one callable or a list), `http_client` and `headers` (applied last). A
     * null, false or blank value keeps the default (so `getenv()` of an unset variable does), and so does 0 for a timeout
     * or `max_resumes`. A credential replaces the one set before;
     * an unknown key, a value of the wrong type, both base keys together and a timeout beside an `http_client` throw,
     * before anything is applied.
     *
     * @param  array<string, mixed>  $config
     */
    public function withConfig(#[SensitiveParameter] array $config): self
    {
        $unknown = array_diff(array_keys($config), self::CONFIG_KEYS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown config key ['.implode('], [', $unknown).']; the keys are '.implode(', ', self::CONFIG_KEYS).'.');
        }

        // getenv() gives false for an unset variable, and env() an empty string for an empty line.
        $config = array_map(fn (mixed $value): mixed => $value === false || (is_string($value) && trim($value) === '') ? null : $value, $config);

        $apiKey = self::configString($config['api_key'] ?? null, 'api_key');
        $authToken = self::configString($config['auth_token'] ?? null, 'auth_token');
        $workspaceId = self::configString($config['workspace_id'] ?? null, 'workspace_id');
        $apiVersion = self::configString($config['api_version'] ?? null, 'api_version');
        $baseUri = self::configString($config['base_uri'] ?? null, 'base_uri');
        $baseUrl = self::configString($config['base_url'] ?? null, 'base_url');

        foreach (['api_key' => $apiKey, 'auth_token' => $authToken, 'workspace_id' => $workspaceId] as $key => $value) {
            Headers::sendable($value ?? '', "The [{$key}] config value");
        }

        if ($baseUri !== null && $baseUrl !== null) {
            throw new InvalidArgumentException('Set base_uri (the full API root) or base_url (without /v1), not both.');
        }

        $betas = self::configBetas($config['betas'] ?? null);
        $timeout = self::configSeconds($config['timeout'] ?? null, 'timeout');
        $connectTimeout = self::configSeconds($config['connect_timeout'] ?? null, 'connect_timeout');
        $maxRetries = self::configCount($config['max_retries'] ?? null, 'max_retries');
        $maxResumes = self::configCount($config['max_resumes'] ?? null, 'max_resumes');
        $middleware = self::configMiddleware($config['middleware'] ?? null);
        $headers = self::configHeaders($config['headers'] ?? null);
        $httpClient = $config['http_client'] ?? null;

        if ($httpClient !== null && ! $httpClient instanceof ClientInterface) {
            throw new InvalidArgumentException('The [http_client] config value must be a PSR-18 client.');
        }

        if ($httpClient !== null && ($timeout !== null || $connectTimeout !== null)) {
            throw new InvalidArgumentException('The [timeout] and [connect_timeout] config values apply to the HTTP client the factory builds: set them on your [http_client] instead.');
        }

        // One credential: the key when one is set, the token otherwise, either replacing what an earlier call set.
        if ($apiKey !== null) {
            $this->withApiKey($apiKey);
            $this->authToken = null;
        } elseif ($authToken !== null) {
            $this->withAuthToken($authToken);
            $this->apiKey = null;
        }

        if ($workspaceId !== null) {
            $this->withWorkspaceId($workspaceId);
        }

        if ($apiVersion !== null) {
            $this->withApiVersion($apiVersion);
        }

        if ($baseUri !== null) {
            $this->withBaseUri($baseUri);
        }

        if ($baseUrl !== null) {
            $this->withBaseUrl($baseUrl);
        }

        if ($betas !== []) {
            $this->withHttpHeader('anthropic-beta', implode(',', $betas));
        }

        if ($timeout !== null) {
            $this->withTimeout($timeout);
        }

        if ($connectTimeout !== null) {
            $this->withConnectTimeout($connectTimeout);
        }

        if ($maxRetries !== null) {
            $this->withMaxRetries($maxRetries);
        }

        if ($maxResumes !== null && $maxResumes > 0) {
            $this->withAutoResume($maxResumes);
        }

        foreach ($middleware as $entry) {
            $this->withMiddleware($entry);
        }

        if ($httpClient instanceof ClientInterface) {
            $this->withHttpClient($httpClient);
        }

        foreach ($headers as $name => $value) {
            $this->withHttpHeader($name, $value);
        }

        return $this;
    }

    /**
     * A string setting, trimmed, or null for none.
     */
    private static function configString(#[SensitiveParameter] mixed $value, string $key): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The [{$key}] config value must be a string.");
        }

        return trim($value);
    }

    /**
     * The config's betas, from a list or a comma-separated string: trimmed, without blanks or repeats.
     *
     * @return list<string>
     */
    private static function configBetas(mixed $betas): array
    {
        $betas = is_string($betas) ? explode(',', $betas) : ($betas ?? []);

        if (! is_array($betas)) {
            throw new InvalidArgumentException('The [betas] config value must be a list of beta names or a comma-separated string.');
        }

        $names = [];

        foreach ($betas as $beta) {
            if (! is_string($beta)) {
                throw new InvalidArgumentException('Each beta in the [betas] config value must be a string.');
            }

            if (trim($beta) !== '') {
                $names[] = Headers::sendable(trim($beta), 'Each beta in the [betas] config value');
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * A timeout in seconds; null for none or 0, which keep the HTTP client's default.
     */
    private static function configSeconds(mixed $seconds, string $key): ?float
    {
        if ($seconds === null) {
            return null;
        }

        if (! is_numeric($seconds) || (float) $seconds < 0) {
            throw new InvalidArgumentException("The [{$key}] config value must be a number of seconds.");
        }

        return (float) $seconds > 0 ? (float) $seconds : null;
    }

    /**
     * A count: a whole number of 0 or more, or null for none.
     */
    private static function configCount(mixed $count, string $key): ?int
    {
        if ($count === null) {
            return null;
        }

        if (is_int($count) && $count >= 0) {
            return $count;
        }

        if (is_string($count) && ctype_digit(trim($count))) {
            return (int) trim($count);
        }

        throw new InvalidArgumentException("The [{$key}] config value must be a whole number of 0 or more.");
    }

    /**
     * The config's middleware: one callable or a list of them.
     *
     * @return list<callable>
     */
    private static function configMiddleware(mixed $middleware): array
    {
        if ($middleware === null) {
            return [];
        }

        // An array is a list, never an [object, method] callable.
        if (! is_array($middleware) && is_callable($middleware)) {
            return [$middleware];
        }

        if (! is_array($middleware)) {
            throw new InvalidArgumentException('The [middleware] config value must be a callable or a list of them.');
        }

        $entries = [];

        foreach ($middleware as $entry) {
            if (! is_callable($entry)) {
                throw new InvalidArgumentException('Each middleware must be callable: fn (RequestInterface $request, Closure $next): ResponseInterface. An array is read as a list, so pass a method as $object->handle(...).');
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The config's headers by name, without the null or blank ones; a boolean (env() gives one for `true`) is sent as
     * `true` or `false`.
     *
     * @return array<string, string>
     */
    private static function configHeaders(#[SensitiveParameter] mixed $headers): array
    {
        if ($headers === null) {
            return [];
        }

        if (! is_array($headers)) {
            throw new InvalidArgumentException('The [headers] config value must be an array of header values by name.');
        }

        $values = [];

        foreach ($headers as $name => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }

            if (! is_string($name) || ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value))) {
                throw new InvalidArgumentException('Each header in the [headers] config value must be a string, int, float or bool under its name.');
            }

            if ($value !== null && trim((string) $value) !== '') {
                $values[$name] = Headers::sendable((string) $value, "The [{$name}] header");
            }
        }

        return $values;
    }

    /**
     * Creates a new Anthropic Client.
     */
    public function make(): Client
    {
        if ($this->httpClient !== null && ($this->timeout !== null || $this->connectTimeout !== null)) {
            throw new InvalidArgumentException('withTimeout() and withConnectTimeout() apply to the HTTP client the factory builds: set the timeouts on the client you passed to withHttpClient() instead.');
        }

        if ($this->autoResume !== null && $this->fallsBackOnRefusals) {
            throw new InvalidArgumentException('withAutoResume() (`max_resumes` in a config) and RefusalFallbackMiddleware can\'t be combined: send the `fallbacks` parameter for refusals where the API takes it, or leave one of them out.');
        }

        // a platform authenticates its own way, so credentials only reach Anthropic's own API
        $credentials = $this->platform === null ? $this->credentials : null;

        if ($credentials !== null && (($this->apiKey !== null && $this->apiKey !== '') || ($this->authToken !== null && $this->authToken !== ''))) {
            throw new InvalidArgumentException('Pass the factory one credential: an API key, an auth token or credentials.');
        }

        $headers = Headers::create();

        // A platform authenticates its own way, so the first-party credential never goes to its host.
        if ($this->apiKey !== null && $this->platform === null) {
            $headers = Headers::withAuthorization(ApiKey::from($this->apiKey));
        }

        if ($this->authToken !== null && $this->authToken !== '' && $this->platform === null) {
            $headers = $headers->withCustomHeader('Authorization', 'Bearer '.$this->authToken);
        }

        $headers = $headers->withCustomHeader('anthropic-version', $this->apiVersion ?: '2023-06-01');

        foreach ($this->headers as $name => $value) {
            // a platform sends its own credential and names its own workspace
            if ($this->platform === null || ! in_array(strtolower($name), ['x-api-key', 'authorization', 'anthropic-workspace-id'], true)) {
                $headers = $headers->withCustomHeader($name, $value);
            }
        }

        foreach ($this->platform?->headers() ?? [] as $name => $value) {
            $headers = $headers->withCustomHeader($name, Headers::sendable($value, "The platform's [{$name}] header"));
        }

        // a profile's workspace, unless one of yours was set
        foreach ($credentials?->headers() ?? [] as $name => $value) {
            if (! array_key_exists(strtolower($name), array_change_key_case($this->headers))) {
                $headers = $headers->withCustomHeader($name, Headers::sendable($value, "The credentials' [{$name}] header"));
            }
        }

        $baseUri = BaseUri::from($this->platform?->baseUri() ?? ($this->baseUri ?: self::apiRoot($credentials?->baseUrl()) ?? 'api.anthropic.com/v1'));

        // the platform's or the credentials' step runs innermost, after every middleware of the caller's
        $middleware = $this->middleware;
        $innermost = $this->platform?->middleware() ?? $credentials?->middleware();

        if ($innermost !== null) {
            $middleware[] = $innermost;
        }

        $queryParams = QueryParams::create();
        foreach ($this->queryParams as $name => $value) {
            $queryParams = $queryParams->withParam($name, $value);
        }

        // Only a client from withHttpClient() is kept: a built one would make the next make() refuse the timeouts.
        $client = $this->httpClient ?? $this->makeHttpClient();

        $sendAsync = $this->makeStreamHandler($client);

        // Timeouts exist only for the Guzzle client built here (make() refuses them beside yours), so only theirs are known.
        $transporter = new HttpTransporter($client, $baseUri, $headers, $queryParams, $sendAsync, $this->maxRetries, $middleware, $this->logger, $this->retrySleep, $this->timeout, $this->connectTimeout, $this->streamCompletionHandler, $this->autoResume);

        return new Client($transporter);
    }

    /**
     * A base URL as `withBaseUrl()` takes it (the official SDKs' meaning, without `/v1`), as the API root; null when
     * it's blank.
     */
    private static function apiRoot(?string $baseUrl): ?string
    {
        $baseUrl = rtrim(trim($baseUrl ?? ''), '/');

        if ($baseUrl === '') {
            return null;
        }

        return str_ends_with($baseUrl, '/v1') ? $baseUrl : $baseUrl.'/v1';
    }

    /**
     * Builds a Guzzle client when a timeout is set, otherwise finds one through PSR-18 HTTP Client Discovery.
     */
    private function makeHttpClient(): ClientInterface
    {
        if ($this->timeout === null && $this->connectTimeout === null) {
            return Psr18ClientDiscovery::find();
        }

        if (! class_exists(GuzzleClient::class)) {
            throw new InvalidArgumentException('withTimeout() and withConnectTimeout() configure a Guzzle client, which isn\'t installed: run `composer require guzzlehttp/guzzle`, or pass a client with its own timeouts to withHttpClient().');
        }

        return new GuzzleClient(array_filter([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
        ], fn (int|float|null $seconds): bool => $seconds !== null));
    }

    /**
     * Creates a new stream handler for "stream" requests.
     */
    private function makeStreamHandler(ClientInterface $client): Closure
    {
        if (! is_null($this->streamHandler)) {
            return $this->streamHandler;
        }

        if ($client instanceof GuzzleClient) {
            // No redirect is followed, as sendRequest() follows none: one would take the key and the body to another host.
            $options = ['stream' => true, 'allow_redirects' => false];
            $timeout = $client->getConfig('timeout');

            // Guzzle 8, which NetworkException came with, lets a stream be silent for 60 seconds whatever its timeout is,
            // unless it's told otherwise; Guzzle 7 for its timeout.
            if (class_exists(NetworkException::class) && is_numeric($timeout) && $timeout > 0 && $client->getConfig('read_timeout') === null) {
                $options['read_timeout'] = (float) $timeout;
            }

            return fn (RequestInterface $request): ResponseInterface => $client->send($request, $options);
        }

        if ($client instanceof Psr18Client) { // @phpstan-ignore-line
            return fn (RequestInterface $request): ResponseInterface => $client->sendRequest($request); // @phpstan-ignore-line
        }

        return function (RequestInterface $_): never {
            throw new Exception('To use stream requests you must provide an stream handler closure via the Anthropic factory.');
        };
    }
}
