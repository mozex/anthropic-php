<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Credentials\Credentials;
use Anthropic\Credentials\ProfileFile;
use Anthropic\Credentials\TokenCache;
use Anthropic\Credentials\Unauthorized;
use Anthropic\Credentials\WorkloadIdentity;
use Anthropic\Exceptions\AuthenticationException;
use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\Exceptions\PermissionDeniedException;
use Anthropic\Exceptions\UnsafeFileException;
use Anthropic\Platforms\GoogleCloud;
use Anthropic\Platforms\Vertex;
use Anthropic\ValueObjects\AccessToken;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\ProjectIdProviderInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// The rule, service account, workspace, organization, identity token and access token are the workload identity
// federation reference's examples, their trailing dots dropped; the expiries and second tokens are composed.

const FEDERATION_RULE = 'fdrl_';
const SERVICE_ACCOUNT = 'svac_';
const WORKSPACE = 'wrkspc_';
const ORGANIZATION = '00000000-0000-0000-0000-000000000000';
const IDENTITY_TOKEN = 'eyJhbGciOiJSUzI1NiIs';
const ACCESS_TOKEN = 'sk-ant-oat01-';

/**
 * The token endpoint's answer.
 */
function tokenAnswer(string $token = ACCESS_TOKEN, int $expiresIn = 3600, array $extra = []): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $expiresIn, 'scope' => 'workspace:developer', ...$extra]));
}

/**
 * A config directory of its own, with the files given, removed after the test.
 *
 * @param  array<string, string>  $files
 */
function configDirectory(array $files): string
{
    $directory = sys_get_temp_dir().'/anthropic-credentials-'.bin2hex(random_bytes(6));
    mkdir($directory);

    foreach ($files as $path => $contents) {
        is_dir(dirname("{$directory}/{$path}")) || mkdir(dirname("{$directory}/{$path}"), 0777, true);
        file_put_contents("{$directory}/{$path}", $contents);
        // the modes the client asks for, whatever this machine's umask gives a new file
        chmod("{$directory}/{$path}", str_contains($path, 'credentials/') ? 0600 : 0644);
    }

    $GLOBALS['anthropicConfigDirectories'][] = $directory;

    return $directory;
}

/**
 * Runs the callback without the suite's ANTHROPIC_CONFIG_DIR, the profiles read from the platform's own place under the
 * home directory given.
 */
function withHomeProfiles(string $home, Closure $callback): mixed
{
    $saved = [$_ENV['ANTHROPIC_CONFIG_DIR'] ?? null, $_SERVER['ANTHROPIC_CONFIG_DIR'] ?? null, getenv('ANTHROPIC_CONFIG_DIR')];
    unset($_ENV['ANTHROPIC_CONFIG_DIR'], $_SERVER['ANTHROPIC_CONFIG_DIR']);
    putenv('ANTHROPIC_CONFIG_DIR');

    try {
        return withPlatformEnvironment([DIRECTORY_SEPARATOR === '\\' ? 'APPDATA' : 'HOME' => $home], $callback);
    } finally {
        [$_ENV['ANTHROPIC_CONFIG_DIR'], $_SERVER['ANTHROPIC_CONFIG_DIR']] = [$saved[0], $saved[1]];
        putenv('ANTHROPIC_CONFIG_DIR='.$saved[2]);
    }
}

afterEach(function () {
    foreach ($GLOBALS['anthropicConfigDirectories'] ?? [] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        @rmdir($directory);
    }

    $GLOBALS['anthropicConfigDirectories'] = [];
});

/**
 * The JSON a sent request carried.
 *
 * @param  array<int, array<string, mixed>>  $history
 * @return array<string, mixed>
 */
function sentJson(array $history, int $index = 0): array
{
    return json_decode((string) sentRequest($history, $index)->getBody(), true);
}

test('workload identity exchanges the identity token for an access token, as the reference shows the request', function () {
    $exchanges = [];
    $identity = configDirectory(['token' => IDENTITY_TOKEN."\n"]);
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityTokenFile: "{$identity}/token", workspaceId: WORKSPACE, httpClient: platformHttp($exchanges, tokenAnswer()));

    $token = $provider->fetchToken();
    $request = sentRequest($exchanges);

    expect((string) $request->getUri())->toBe('https://api.anthropic.com/v1/oauth/token')
        ->and($request->getHeaderLine('anthropic-beta'))->toBe('oauth-2025-04-20,oidc-federation-2026-04-01')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and(sentJson($exchanges))->toBe([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            // read from the file and trimmed
            'assertion' => IDENTITY_TOKEN,
            'federation_rule_id' => FEDERATION_RULE,
            'organization_id' => ORGANIZATION,
            'service_account_id' => SERVICE_ACCOUNT,
            'workspace_id' => WORKSPACE,
        ])
        ->and($token->token())->toBe(ACCESS_TOKEN)
        ->and($token->expiresAt)->toBeGreaterThan(time() + 3500)
        // the token never shows in a dump
        ->and(print_r($token, true))->not->toContain(ACCESS_TOKEN)
        ->and(print_r($provider, true))->not->toContain(IDENTITY_TOKEN);
});

test('the identity token file is read again on every exchange, so a rotated one goes out', function () {
    $exchanges = [];
    $identity = configDirectory(['token' => 'first-identity-token']);
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityTokenFile: "{$identity}/token", httpClient: platformHttp($exchanges, tokenAnswer(), tokenAnswer('sk-ant-oat01-second')));

    $provider->fetchToken();
    file_put_contents("{$identity}/token", 'rotated-identity-token');
    $second = $provider->fetchToken();

    expect(sentJson($exchanges)['assertion'])->toBe('first-identity-token')
        ->and(sentJson($exchanges, 1)['assertion'])->toBe('rotated-identity-token')
        ->and($second->token())->toBe('sk-ant-oat01-second')
        // no workspace given, none sent
        ->and(sentJson($exchanges))->not->toHaveKey('workspace_id');
});

test('a refused exchange names the error, never the assertion, with the hints for a 401', function () {
    $exchanges = [];
    // the reference: every assertion denial is the same opaque 401
    $refusal = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"Authentication failed"}}');
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, $refusal));

    try {
        $provider->fetchToken();
        $exception = null;
    } catch (OAuthException $exception) {
    }

    expect($exception)->toBeInstanceOf(OAuthException::class)
        ->and($exception->statusCode)->toBe(401)
        ->and($exception->getMessage())->toStartWith('Token exchange failed with status 401: {"error":{"type":"authentication_error","message":"Authentication failed"}}')
        ->and($exception->getMessage())->toContain('set ANTHROPIC_WORKSPACE_ID')
        ->and($exception->getMessage())->not->toContain(IDENTITY_TOKEN);
});

test('an exchange without an answer is an OAuth failure the client doesn\'t retry, and the endpoint must be https', function () {
    $exchanges = [];
    $history = [];
    $refused = fn () => new ConnectException('Connection refused', new Request('POST', 'https://api.anthropic.com/v1/oauth/token'));
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, $refused(), $refused(), tokenAnswer()));

    try {
        $provider->fetchToken();
        $failure = null;
    } catch (OAuthException $exception) {
        $failure = $exception;
    }

    // a request that timed out may have spent an identity token good for one exchange: the caller decides
    $client = Anthropic::factory()->withCredentials(Credentials::token($provider))->withHttpClient(platformHttp($history, platformAnswer()))->withMaxRetries(2)->withRetrySleep(fn () => null)->make();

    expect($failure?->statusCode)->toBe(0)
        ->and($failure?->getMessage())->toBe('Token exchange got no answer from the token endpoint: Connection refused')
        // the HTTP client's exception holds the request, the identity token in its body
        ->and($failure?->getPrevious())->toBeNull()
        ->and(fn () => $client->messages()->create(platformMessage()))->toThrow(OAuthException::class)
        ->and($exchanges)->toHaveCount(2)
        ->and($history)->toBe([])
        ->and(fn () => new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, baseUrl: 'http://api.example.com'))->toThrow(InvalidArgumentException::class, 'must use HTTPS')
        ->and(new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, baseUrl: 'http://localhost:8080'))->toBeInstanceOf(WorkloadIdentity::class)
        ->and(fn () => new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION))->toThrow(InvalidArgumentException::class, 'one identity token')
        ->and(fn () => new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, identityTokenFile: '/var/run/secrets/anthropic.com/token'))->toThrow(InvalidArgumentException::class, 'one identity token');
});

test('a failed exchange never shows what was sent, though the endpoint or a proxy echoes it', function (Response|Throwable $answer, string $message) {
    $exchanges = [];
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, workspaceId: WORKSPACE, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, $answer));

    try {
        $provider->fetchToken();
        $exception = null;
    } catch (OAuthException $exception) {
    }

    expect($exception?->getMessage())->toStartWith($message)
        ->and($exception?->getMessage())->not->toContain(substr(IDENTITY_TOKEN, 0, 16))
        ->and($exception?->getPrevious())->toBeNull();
})->with([
    // composed: echoes of the request
    'the whole body echoed' => [new Response(502, [], 'Bad gateway: {"grant_type":"urn:ietf:params:oauth:grant-type:jwt-bearer","assertion":"'.IDENTITY_TOKEN.'"}'), 'Token exchange failed with status 502: Bad gateway: {"grant_type":"urn:ietf:params:oauth:grant-type:jwt-bearer","assertion":"********"}'],
    'a piece of it, cut short' => [new Response(400, [], 'cannot parse assertion='.substr(IDENTITY_TOKEN, 0, 18).'...'), 'Token exchange failed with status 400: cannot parse assertion=********'],
    'its start and its end' => [new Response(400, [], 'bad token '.substr(IDENTITY_TOKEN, 0, 8).'...'.substr(IDENTITY_TOKEN, 2)), 'Token exchange failed with status 400: bad token '.substr(IDENTITY_TOKEN, 0, 8).'...********'],
    'in a path' => [new Response(404, [], 'no route for /oauth/'.substr(IDENTITY_TOKEN, 0, 17).'/token'), 'Token exchange failed with status 404: no route for /oauth/********/token'],
    'in the error fields' => [new Response(400, [], json_encode(['error' => 'invalid_grant', 'error_description' => 'bad assertion '.IDENTITY_TOKEN])), 'Token exchange failed with status 400: {"error":"invalid_grant","error_description":"bad assertion ********"}'],
    'cut by this client' => [new Response(400, [], str_repeat('x', 250).' '.IDENTITY_TOKEN), 'Token exchange failed with status 400: '.str_repeat('x', 250).' *****...'],
    'in the HTTP client\'s message' => [new ConnectException('Refused: '.IDENTITY_TOKEN, new Request('POST', 'https://api.anthropic.com/v1/oauth/token')), 'Token exchange got no answer from the token endpoint: Refused: ********'],
    'a URL that holds a password' => [new ConnectException('Refused for https://user:secret@proxy.example.com', new Request('POST', 'https://api.anthropic.com/v1/oauth/token')), 'Token exchange got no answer from the token endpoint: the reason is left out'],
]);

test('a refusal\'s text is cut at 256 characters, not bytes, and at bytes when it isn\'t UTF-8', function (string $body, string $shown) {
    $exchanges = [];
    $provider = new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, new Response(502, [], $body)));

    expect(fn () => $provider->fetchToken())->toThrow(OAuthException::class, "Token exchange failed with status 502: {$shown}");
})->with([
    'UTF-8' => [str_repeat('é', 300), str_repeat('é', 256).'...'],
    'not UTF-8' => [str_repeat("\xE9", 300), str_repeat("\xE9", 256).'...'],
    'short' => ['Bad gateway', 'Bad gateway'],
]);

test('no trace or message of a failed exchange holds a token, a body or a URL\'s password', function (Closure $build, string $message, string $secret) {
    // Flare turns this off to collect the arguments
    $ignoreArgs = (string) ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        $build();
        $exception = null;
    } catch (Throwable $exception) {
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $held = false;

    for ($each = $exception; $each !== null; $each = $each->getPrevious()) {
        // the frames in this package and what it calls, not this test's own
        $frames = array_filter($each->getTrace(), fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Anthropic\\') || str_starts_with($frame['function'], 'json_'));
        $held = $held || traceHolds(array_column($frames, 'args'), $secret) || str_contains($each->getMessage(), $secret);
    }

    expect($exception)->not->toBeNull()
        ->and($exception?->getMessage())->toContain($message)
        ->and($held)->toBeFalse();
})->with([
    'an answer that isn\'t JSON' => [function (): void {
        $exchanges = [];
        (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, new Response(200, [], '{"access_token":"sk-ant-oat01-minted"'))))->fetchToken();
    }, 'Invalid JSON in the Token exchange response', 'sk-ant-oat01-minted'],
    'an identity token that isn\'t UTF-8' => [function (): void {
        $exchanges = [];
        (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN."\xE9", httpClient: platformHttp($exchanges, tokenAnswer())))->fetchToken();
    }, 'isn\'t UTF-8 text', IDENTITY_TOKEN],
    'an endpoint without HTTPS' => [fn () => Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, baseUrl: 'http://user:url-password@api.example.com'), 'must use HTTPS (the URL given is left out', 'url-password'],
]);

test('an identity token goes out trimmed, and an empty one is never sent', function () {
    $exchanges = [];
    $directory = configDirectory(['token' => "\n"]);
    $http = platformHttp($exchanges, tokenAnswer(), tokenAnswer());
    $file = "{$directory}/token";

    (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: ' '.IDENTITY_TOKEN."\n", httpClient: $http))->fetchToken();
    (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityTokenProvider: fn (): string => IDENTITY_TOKEN."\n", httpClient: $http))->fetchToken();

    expect(sentJson($exchanges)['assertion'])->toBe(IDENTITY_TOKEN)
        ->and(sentJson($exchanges, 1)['assertion'])->toBe(IDENTITY_TOKEN)
        ->and(fn () => (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityTokenFile: $file, httpClient: $http))->fetchToken())->toThrow(RuntimeException::class, "The identity token file {$file} is empty.")
        ->and(fn () => (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityTokenProvider: fn (): string => ' ', httpClient: $http))->fetchToken())->toThrow(InvalidArgumentException::class, 'The identity token provider gave no token.')
        ->and(fn () => new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: ' '))->toThrow(InvalidArgumentException::class, 'one identity token')
        ->and($exchanges)->toHaveCount(2);
});

test('a client with credentials sends a token fetched once, as a bearer with the OAuth beta, never an API key', function () {
    $exchanges = [];
    $history = [];
    $seen = [];
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer())))
        ->withHttpHeader('x-api-key', 'sk-ant-first-party')
        ->withMiddleware(function (RequestInterface $request, Closure $next) use (&$seen): ResponseInterface {
            $seen[] = $request;

            return $next($request);
        })
        ->withHttpClient(platformHttp($history, platformAnswer(), platformAnswer()))
        ->make();

    $client->messages()->create([...platformMessage(), 'betas' => ['context-1m-2025-08-07']]);
    $client->messages()->create(platformMessage());

    expect($exchanges)->toHaveCount(1)
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer '.ACCESS_TOKEN)
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('context-1m-2025-08-07,oauth-2025-04-20')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-beta'))->toBe('oauth-2025-04-20')
        ->and(sentRequest($history)->hasHeader('x-api-key'))->toBeFalse()
        // the caller's middleware sees neither the token nor the exchange
        ->and($seen)->toHaveCount(2)
        ->and($seen[0]->hasHeader('Authorization'))->toBeFalse();
});

test('a 401 sends once more with another token', function () {
    $exchanges = [];
    $history = [];
    $unauthorized = fn () => new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}');
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer(), tokenAnswer('sk-ant-oat01-second'), tokenAnswer('sk-ant-oat01-third'))))
        ->withHttpClient(platformHttp($history, $unauthorized(), platformAnswer(), $unauthorized(), $unauthorized()))
        ->make();

    $client->messages()->create(platformMessage());

    expect($history)->toHaveCount(2)
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer sk-ant-oat01-second')
        ->and(json_decode((string) sentRequest($history, 1)->getBody(), true))->toBe(platformMessage())
        // once only: a second 401 is the caller's
        ->and(fn () => $client->messages()->create(platformMessage()))->toThrow(AuthenticationException::class)
        ->and($history)->toHaveCount(4)
        ->and($exchanges)->toHaveCount(3);
});

test('a 401 isn\'t sent again when the body can\'t be read again, or there\'s no other token, and its body stays readable', function (bool $renews, bool $seekable) {
    $sent = [];
    $renewed = [];
    $body = FnStream::decorate(Utils::streamFor('{}'), ['isSeekable' => fn (): bool => $seekable]);
    $response = Unauthorized::retryOnce(new Request('POST', 'https://api.anthropic.com/v1/files', [], $body), fn (): string => 'token', function (RequestInterface $request, string $token) use (&$sent): Response {
        $sent[] = $token;

        return new Response(401, [], 'the API\'s own error');
    }, function (string $refused) use (&$renewed, $renews): bool {
        $renewed[] = $refused;

        return $renews;
    });

    expect((string) $response->getBody())->toBe('the API\'s own error')
        ->and($sent)->toBe(['token'])
        // asked all the same, so the next request has another
        ->and($renewed)->toBe(['token']);
})->with(['a body read once' => [true, false], 'no other token' => [false, true]]);

test('a 401 keeps a token that can\'t be replaced, and the API\'s own error is thrown', function () {
    $exchanges = [];
    $history = [];
    // the errors page: a 401 that "is not a problem with your credential"
    $refused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"CORS requests are not allowed for this Organization because of its settings"}}');
    // the identity token was good for one exchange
    $reused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"Authentication failed"}}');
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer(), $reused)))
        ->withHttpClient(platformHttp($history, $refused, platformAnswer()))
        ->make();

    expect(fn () => $client->messages()->create(platformMessage()))->toThrow(AuthenticationException::class, 'CORS requests are not allowed for this Organization')
        ->and($exchanges)->toHaveCount(2)
        ->and($history)->toHaveCount(1);

    $client->messages()->create(platformMessage());

    expect(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer '.ACCESS_TOKEN)
        ->and($exchanges)->toHaveCount(2);
});

test('after a 401 an exchange to try later is thrown as such, and the token stays', function (Response|Throwable $answer, int $status) {
    $exchanges = [];
    $history = [];
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer(), $answer)))
        ->withHttpClient(platformHttp($history, new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'), platformAnswer()))
        ->make();

    expect(fn () => $client->messages()->create(platformMessage()))->toThrow(fn (OAuthException $exception) => expect($exception->statusCode)->toBe($status));

    $client->messages()->create(platformMessage());

    expect(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer '.ACCESS_TOKEN)
        ->and($exchanges)->toHaveCount(2);
})->with([
    'no answer' => [fn () => new ConnectException('Connection refused', new Request('POST', 'https://api.anthropic.com/v1/oauth/token')), 0],
    'a 503' => [fn () => new Response(503), 503],
    'a 429' => [fn () => new Response(429), 429],
]);

test('after a 401, a token that can\'t be asked for leaves the API\'s error', function () {
    $exchanges = [];
    $history = [];
    $directory = configDirectory(['token' => IDENTITY_TOKEN]);
    $refused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}');
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, identityTokenFile: "{$directory}/token", httpClient: platformHttp($exchanges, tokenAnswer())))
        ->withHttpClient(platformHttp($history, platformAnswer(), $refused))
        ->make();
    $client->messages()->create(platformMessage());
    // emptied as it rotates
    file_put_contents("{$directory}/token", '');

    expect(fn () => $client->messages()->create(platformMessage()))->toThrow(AuthenticationException::class, 'invalid token')
        ->and($exchanges)->toHaveCount(1);
});

test('after a 401, a provider of your own that\'s out of reach is retried, and an unsafe file is thrown', function () {
    $history = [];
    $answers = [new AccessToken('revoked'), new ConnectionException(new ConnectException('Connection refused', new Request('GET', 'https://vault.example.com'))), new AccessToken('fresh')];
    $provider = new class($answers) implements TokenProviderContract
    {
        /**
         * @param  list<AccessToken|Throwable>  $answers
         */
        public function __construct(private array $answers) {}

        public function fetchToken(): AccessToken
        {
            $answer = array_shift($this->answers);

            return $answer instanceof AccessToken ? $answer : throw $answer;
        }
    };
    $refused = fn (): Response => new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}');
    $client = Anthropic::factory()
        ->withCredentials(Credentials::token($provider))
        ->withHttpClient(platformHttp($history, $refused(), $refused(), platformAnswer()))
        ->withMaxRetries(1)
        ->withRetrySleep(fn () => null)
        ->make();

    $client->messages()->create(platformMessage());

    $unsafe = new TokenCache(new $provider([new AccessToken('revoked'), new UnsafeFileException('The profile file is refused')]));

    expect(array_map(fn (int $index): string => sentRequest($history, $index)->getHeaderLine('Authorization'), [0, 1, 2]))->toBe(['Bearer revoked', 'Bearer revoked', 'Bearer fresh'])
        ->and(fn () => $unsafe->renew($unsafe->fetchToken()))->toThrow(UnsafeFileException::class);
});

test('a 401 resends the whole body, and a 403 isn\'t about the token', function () {
    $exchanges = [];
    $history = [];
    $bodies = [];
    $error = fn (int $status): Response => new Response($status, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"permission_error","message":"not allowed"}}');
    // the body read to its end, as an HTTP client leaves it
    $read = function (int $status) use (&$bodies, $error): Closure {
        return function (RequestInterface $request) use (&$bodies, $status, $error): Response {
            $bodies[] = $request->getBody()->getContents();

            return $status === 200 ? platformAnswer() : $error($status);
        };
    };
    $client = Anthropic::factory()
        ->withCredentials(Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer(), tokenAnswer('sk-ant-oat01-second'))))
        ->withHttpClient(platformHttp($history, $read(401), $read(200), $read(403)))
        ->make();

    $client->messages()->create(platformMessage());

    expect($bodies[0])->toContain('Hello, Claude')
        ->and($bodies[1])->toBe($bodies[0])
        ->and(fn () => $client->messages()->create(platformMessage()))->toThrow(PermissionDeniedException::class, 'not allowed')
        ->and($history)->toHaveCount(3)
        ->and($exchanges)->toHaveCount(2);
});

test('a 401 isn\'t sent again with the token it refused', function () {
    $history = [];
    $refused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}');
    $provider = new class implements TokenProviderContract
    {
        public function fetchToken(): AccessToken
        {
            return new AccessToken(ACCESS_TOKEN);
        }
    };
    $client = Anthropic::factory()->withCredentials(Credentials::token($provider))->withHttpClient(platformHttp($history, $refused))->make();

    expect(fn () => $client->messages()->create(platformMessage()))->toThrow(AuthenticationException::class, 'invalid x-api-key')
        ->and($history)->toHaveCount(1);
});

test('a token another request replaced already is sent without asking for one more', function () {
    $exchanges = [];
    $provider = new TokenCache(new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges, tokenAnswer(), tokenAnswer('sk-ant-oat01-second'))));
    $first = $provider->fetchToken();

    expect($provider->renew($first))->toBeTrue()
        ->and($provider->renew($first))->toBeTrue()
        ->and($provider->fetchToken()->token())->toBe('sk-ant-oat01-second')
        ->and($exchanges)->toHaveCount(2);
});

test('the factory takes one credential, and a platform replaces the credentials', function () {
    $exchanges = [];
    $history = [];
    // an exchange would find no answer queued, and throw
    $credentials = Credentials::workloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, httpClient: platformHttp($exchanges));

    expect(fn () => Anthropic::factory()->withApiKey('sk-ant-first-party')->withCredentials($credentials)->make())->toThrow(InvalidArgumentException::class, 'one credential')
        ->and(fn () => Anthropic::factory()->withAuthToken('sk-ant-oat01-token')->withCredentials($credentials)->make())->toThrow(InvalidArgumentException::class, 'one credential')
        // a blank key is none
        ->and(Anthropic::factory()->withApiKey('')->withCredentials($credentials)->make())->toBeInstanceOf(Client::class);

    Anthropic::factory()
        ->withCredentials($credentials)
        ->withPlatform(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', tokenProvider: fn (): string => 'google-token'))
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make()
        ->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer google-token')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->not->toContain('oauth-2025-04-20')
        ->and($exchanges)->toBe([]);
});

test('a token a header can\'t carry is refused without being shown, and never kept', function () {
    $history = [];
    $provider = new class implements TokenProviderContract
    {
        public int $calls = 0;

        public function fetchToken(): AccessToken
        {
            return new AccessToken(++$this->calls === 1 ? "sk-ant-oat01-secret\nfrom a file" : ACCESS_TOKEN);
        }
    };
    $client = Anthropic::factory()
        ->withCredentials(Credentials::token($provider))
        ->withHttpClient(platformHttp($history, platformAnswer()))
        ->make();

    try {
        $client->messages()->create(platformMessage());
        $message = null;
    } catch (InvalidArgumentException $exception) {
        $message = $exception->getMessage();
    }

    $sent = $history;
    $client->messages()->create(platformMessage());

    expect($message)->toBe('The token provider gave a token a header can\'t carry.')
        ->and($sent)->toBe([])
        ->and(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer '.ACCESS_TOKEN);
});

test('the cache asks again past the advisory point, keeps its token while that fails, and throws within the last 30 seconds', function () {
    $provider = new class implements TokenProviderContract
    {
        /** @var list<int|null> */
        public array $expiries = [];

        public int $calls = 0;

        public function fetchToken(): AccessToken
        {
            $this->calls++;
            $expiresAt = array_shift($this->expiries);

            return $expiresAt === null ? throw new OAuthException(0, 'Token exchange got no answer from the token endpoint') : new AccessToken("token-{$this->calls}", $expiresAt);
        }
    };
    $cache = new class($provider) extends TokenCache
    {
        public int $now = 0;

        protected function now(): int
        {
            return $this->now;
        }
    };
    $at = function (int $now) use ($cache): string {
        $cache->now = $now;

        return $cache->fetchToken()->token();
    };

    // an hour's token, asked again two minutes before it expires: a failure, none for 10 seconds, another failure
    $provider->expiries = [1_003_600, null, null, null];
    $hour = [$at(1_000_000), $at(1_003_470), $at(1_003_490), $at(1_003_495), $at(1_003_501)];
    $calls = $provider->calls;

    // within the last 30 seconds a failure is the caller's
    expect(fn () => $at(1_003_575))->toThrow(OAuthException::class);

    // a token for 100 seconds, asked again halfway through its life
    $provider->expiries = [2_000_100, 2_000_200];
    $short = [$at(2_000_000), $at(2_000_049), $at(2_000_050)];

    expect($hour)->toBe(['token-1', 'token-1', 'token-1', 'token-1', 'token-1'])
        ->and($calls)->toBe(3)
        ->and($short)->toBe(['token-5', 'token-5', 'token-6'])
        // a cache around another takes its provider: one schedule; a subclass keeps its own store
        ->and((new TokenCache(new TokenCache($provider)))->provider())->toBe($provider)
        ->and((new TokenCache($cache))->provider())->toBe($cache);
});

test('a federation profile exchanges with its own fields, its workspace in the exchange, its base URL the client\'s', function () {
    $exchanges = [];
    $history = [];
    $directory = configDirectory([
        'token' => IDENTITY_TOKEN,
        // the reference's federation profile example
        'configs/production.json' => json_encode([
            'version' => '1.0',
            'authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => FEDERATION_RULE, 'service_account_id' => SERVICE_ACCOUNT, 'identity_token' => ['source' => 'file', 'path' => 'TOKEN_PATH']],
            'organization_id' => ORGANIZATION,
            'workspace_id' => WORKSPACE,
            'base_url' => 'https://api.anthropic.com',
        ]),
    ]);
    file_put_contents("{$directory}/configs/production.json", str_replace('TOKEN_PATH', addslashes("{$directory}/token"), (string) file_get_contents("{$directory}/configs/production.json")));

    $credentials = Credentials::fromProfile('production', $directory, platformHttp($exchanges, tokenAnswer()));
    $client = Anthropic::factory()->withCredentials($credentials)->withHttpClient(platformHttp($history, platformAnswer()))->make();
    $client->messages()->create(platformMessage());

    expect(sentJson($exchanges))->toBe(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => IDENTITY_TOKEN, 'federation_rule_id' => FEDERATION_RULE, 'organization_id' => ORGANIZATION, 'service_account_id' => SERVICE_ACCOUNT, 'workspace_id' => WORKSPACE])
        ->and((string) sentRequest($history)->getUri())->toBe('https://api.anthropic.com/v1/messages')
        // the minted token is scoped already
        ->and(sentRequest($history)->hasHeader('anthropic-workspace-id'))->toBeFalse()
        ->and($credentials->baseUrl())->toBe('https://api.anthropic.com');
});

test('the environment fills what a profile leaves out, never what it sets', function () {
    $exchanges = [];
    $directory = configDirectory([
        'token' => IDENTITY_TOKEN,
        'configs/staging.json' => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => FEDERATION_RULE]]),
        'configs/pinned.json' => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => 'fdrl_pinned', 'service_account_id' => 'svac_pinned', 'identity_token' => ['source' => 'literal', 'token' => 'pinned-identity-token']], 'organization_id' => 'pinned-organization', 'workspace_id' => 'wrkspc_pinned']),
    ]);

    withPlatformEnvironment([
        'ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION,
        'ANTHROPIC_SERVICE_ACCOUNT_ID' => SERVICE_ACCOUNT,
        'ANTHROPIC_WORKSPACE_ID' => WORKSPACE,
        'ANTHROPIC_IDENTITY_TOKEN_FILE' => "{$directory}/token",
        'ANTHROPIC_FEDERATION_RULE_ID' => 'fdrl_environment',
    ], function () use ($directory, &$exchanges) {
        Credentials::fromProfile('staging', $directory, platformHttp($exchanges, tokenAnswer(), tokenAnswer()))->provider()->fetchToken();
        Credentials::fromProfile('pinned', $directory, platformHttp($exchanges, tokenAnswer()))->provider()->fetchToken();
    });

    expect(sentJson($exchanges))->toBe(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => IDENTITY_TOKEN, 'federation_rule_id' => FEDERATION_RULE, 'organization_id' => ORGANIZATION, 'service_account_id' => SERVICE_ACCOUNT, 'workspace_id' => WORKSPACE])
        ->and(sentJson($exchanges, 1))->toBe(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => 'pinned-identity-token', 'federation_rule_id' => 'fdrl_pinned', 'organization_id' => 'pinned-organization', 'service_account_id' => 'svac_pinned', 'workspace_id' => 'wrkspc_pinned']);
});

test('a user login profile refreshes a token with less than two minutes left, writing both back, mode 0600, no temporary file left', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60, 'scope' => 'kept']),
    ]);

    $token = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-refreshed')))->provider()->fetchToken();
    $stored = json_decode((string) file_get_contents("{$directory}/credentials/default.json"), true);

    expect($token->token())->toBe('sk-ant-oat01-refreshed')
        ->and($stored)->toMatchArray(['version' => '1.0', 'type' => 'oauth_token', 'access_token' => 'sk-ant-oat01-refreshed', 'refresh_token' => 'refresh-1', 'scope' => 'kept'])
        ->and($stored['expires_at'])->toBeGreaterThan(time() + 3500)
        ->and(glob("{$directory}/credentials/.cred-*") ?: [])->toBe([]);

    if (DIRECTORY_SEPARATOR !== '\\') {
        expect(fileperms("{$directory}/credentials/default.json") & 0777)->toBe(0600);
    }
});

test('a user login profile serves its stored token, and never serves again the one the API refused', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id'], 'workspace_id' => WORKSPACE]),
        'credentials/default.json' => json_encode(['version' => '1.0', 'type' => 'oauth_token', 'access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 3600]),
    ]);
    $credentials = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-refreshed', 3600, ['refresh_token' => 'refresh-2'])));
    $provider = $credentials->provider();

    $first = $provider->fetchToken();
    // the API refused it
    expect($provider)->toBeInstanceOf(TokenCache::class);
    $provider->invalidate();
    $second = $provider->fetchToken();
    $stored = json_decode((string) file_get_contents("{$directory}/credentials/default.json"), true);

    expect($first->token())->toBe(ACCESS_TOKEN)
        ->and($second->token())->toBe('sk-ant-oat01-refreshed')
        ->and(sentJson($exchanges))->toBe(['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-1', 'client_id' => 'client-id'])
        ->and(sentRequest($exchanges)->getHeaderLine('anthropic-beta'))->toBe('oauth-2025-04-20')
        ->and($stored['access_token'])->toBe('sk-ant-oat01-refreshed')
        ->and($stored['refresh_token'])->toBe('refresh-2')
        // a login profile's workspace goes as a header
        ->and($credentials->headers())->toBe(['anthropic-workspace-id' => WORKSPACE]);
});

test('a refresh token is never taken up again from a file whose writes failed', function () {
    $exchanges = [];
    $stale = json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60]);
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => $stale,
    ]);
    $file = "{$directory}/credentials/default.json";
    // the credentials file can't be replaced while the endpoint answers (a directory stands in its place), so the old
    // tokens stay in it
    $unwritable = fn (string $token, string $refresh): Closure => function () use ($file, $token, $refresh): Response {
        unlink($file);
        mkdir($file);

        return tokenAnswer($token, 3600, ['refresh_token' => $refresh]);
    };
    $restore = function () use ($file, $stale): void {
        rmdir($file);
        file_put_contents($file, $stale);
        chmod($file, 0600);
    };
    $provider = Credentials::fromProfile(null, $directory, platformHttp($exchanges, $unwritable('sk-ant-oat01-second', 'refresh-2'), $unwritable('sk-ant-oat01-third', 'refresh-3'), tokenAnswer('sk-ant-oat01-fourth')))->provider();
    expect($provider)->toBeInstanceOf(TokenCache::class);

    foreach ([true, true, false] as $restoring) {
        $provider->fetchToken();
        $restoring && $restore();
        // the API refused it
        $provider->invalidate();
    }

    // each refresh spends the newest refresh token, never refresh-1 again
    expect(array_map(fn (int $index): string => sentJson($exchanges, $index)['refresh_token'], [0, 1, 2]))->toBe(['refresh-1', 'refresh-2', 'refresh-3']);
});

test('a login whose file can\'t be written isn\'t refreshed, so its refresh token isn\'t spent for nothing', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 3600]),
    ]);
    $provider = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-refreshed')))->provider();
    // Windows keeps a directory's mode out of it, so there the directory goes; elsewhere both turn read-only
    $file = "{$directory}/credentials/default.json";
    $stored = $provider->fetchToken()->token();
    DIRECTORY_SEPARATOR === '\\' ? unlink($file) && rmdir(dirname($file)) : chmod($file, 0400) && chmod(dirname($file), 0500);
    $provider->invalidate();
    // the lock file can't be made there either: PHPUnit reports its warning even under @
    set_error_handler(static fn (): bool => true);

    try {
        expect($stored)->toBe(ACCESS_TOKEN)
            ->and(fn () => $provider->fetchToken())->toThrow(RuntimeException::class, 'the file can\'t be written or replaced')
            ->and($exchanges)->toBe([]);
    } finally {
        restore_error_handler();
        is_dir(dirname($file)) && chmod(dirname($file), 0700);
    }
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere');

test('a stored token that can\'t be refreshed is served until its last 30 seconds', function (int $left, bool $served) {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + $left]),
    ]);
    $file = "{$directory}/credentials/default.json";
    $fetch = fn (): string => Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer()))->provider()->fetchToken()->token();
    chmod($file, 0400);
    DIRECTORY_SEPARATOR === '\\' || chmod(dirname($file), 0500);
    set_error_handler(static fn (): bool => true);

    try {
        // Windows won't put a file in a read-only one's place, as nothing goes in the place of a file mounted on its own
        $served
            ? expect($fetch())->toBe(ACCESS_TOKEN)
            : expect($fetch)->toThrow(RuntimeException::class, 'the file can\'t be written or replaced');

        expect($exchanges)->toBe([])
            ->and(json_decode((string) file_get_contents($file), true)['refresh_token'])->toBe('refresh-1')
            ->and(glob("{$directory}/credentials/.cred-*") ?: [])->toBe([]);
    } finally {
        restore_error_handler();
        chmod(dirname($file), 0700);
        chmod($file, 0600);
    }
})->with(['more than that' => [90, true], 'less' => [25, false]])
    ->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere');

test('a file that takes no write is replaced through its directory', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60]),
    ]);
    $file = "{$directory}/credentials/default.json";
    chmod($file, 0400);

    $token = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-refreshed', 3600, ['refresh_token' => 'refresh-2'])))->provider()->fetchToken();

    expect($token->token())->toBe('sk-ant-oat01-refreshed')
        ->and(json_decode((string) file_get_contents($file), true)['refresh_token'])->toBe('refresh-2');
})->skipOnWindows();

test('one process refreshes a login at a time, and takes the token another one wrote while it waited', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60]),
    ]);
    $file = "{$directory}/credentials/default.json";
    $free = null;
    // another process's try at the lock while the endpoint answers this one
    $answer = function () use ($file, &$free): Response {
        $lock = fopen("{$file}.lock", 'c');
        $free = flock($lock, LOCK_EX | LOCK_NB);
        fclose($lock);

        return tokenAnswer('sk-ant-oat01-refreshed');
    };

    Credentials::fromProfile(null, $directory, platformHttp($exchanges, $answer))->provider()->fetchToken();

    // a process of its own holds the lock, writes its token and lets go
    file_put_contents($file, json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60]));
    $script = $directory.'/other.php';
    file_put_contents($script, '<?php $lock = fopen($argv[1].".lock", "c"); flock($lock, LOCK_EX); echo "locked\n"; usleep(300000); file_put_contents($argv[1], json_encode(["access_token" => "sk-ant-oat01-other", "refresh_token" => "refresh-2", "expires_at" => time() + 3600])); flock($lock, LOCK_UN);');
    $other = proc_open([PHP_BINARY, $script, $file], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $waited = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-second')))->provider()->fetchToken();
    fclose($pipes[1]);
    proc_close($other);

    expect($free)->toBeFalse()
        ->and($waited->token())->toBe('sk-ant-oat01-other')
        // the second client asked the endpoint for nothing
        ->and($exchanges)->toHaveCount(1);
});

test('a refresh token another process wrote is the one spent', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 3600]),
    ]);
    $provider = Credentials::fromProfile(null, $directory, platformHttp($exchanges, tokenAnswer('sk-ant-oat01-refreshed')))->provider();

    $provider->fetchToken();
    // another process refreshed, and its token is near expiry by now
    file_put_contents("{$directory}/credentials/default.json", json_encode(['access_token' => 'sk-ant-oat01-other', 'refresh_token' => 'refresh-other', 'expires_at' => time() + 60]));
    $provider->invalidate();
    $provider->fetchToken();

    expect(sentJson($exchanges)['refresh_token'])->toBe('refresh-other');
});

test('the credentials file is written in place when it can\'t be replaced, so the rotated refresh token is kept', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 60]),
    ]);
    $file = "{$directory}/credentials/default.json";
    $reader = null;
    // another process reads the file while the endpoint answers: Windows refuses to replace a file that's open
    $answer = function () use ($file, &$reader): Response {
        $reader = fopen($file, 'r');

        return tokenAnswer('sk-ant-oat01-refreshed', 3600, ['refresh_token' => 'refresh-2']);
    };

    try {
        $token = Credentials::fromProfile(null, $directory, platformHttp($exchanges, $answer))->provider()->fetchToken();
    } finally {
        is_resource($reader) && fclose($reader);
    }

    $stored = json_decode((string) file_get_contents($file), true);

    expect($token->token())->toBe('sk-ant-oat01-refreshed')
        ->and($stored['access_token'])->toBe('sk-ant-oat01-refreshed')
        ->and($stored['refresh_token'])->toBe('refresh-2')
        ->and(glob("{$directory}/credentials/.cred-*") ?: [])->toBe([]);
});

test('a federation profile whose identity token source is unknown has no credential, and a base URL ending in /v1 is the root', function () {
    $exchanges = [];
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => FEDERATION_RULE, 'service_account_id' => SERVICE_ACCOUNT, 'identity_token' => ['source' => 'vault']], 'organization_id' => ORGANIZATION]),
    ]);
    // the environment's identity token stands in only for a profile without the block
    $credentials = withPlatformEnvironment(['ANTHROPIC_IDENTITY_TOKEN' => IDENTITY_TOKEN], fn (): ?Credentials => Credentials::fromProfile(null, $directory));
    (new WorkloadIdentity(FEDERATION_RULE, ORGANIZATION, SERVICE_ACCOUNT, identityToken: IDENTITY_TOKEN, baseUrl: 'https://gateway.example.com/v1/', httpClient: platformHttp($exchanges, tokenAnswer())))->fetchToken();

    expect($credentials)->toBeNull()
        ->and((string) sentRequest($exchanges)->getUri())->toBe('https://gateway.example.com/v1/oauth/token');
});

test('a profile\'s workspace and base URL give way to the factory\'s own', function () {
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth'], 'workspace_id' => WORKSPACE, 'base_url' => 'https://gateway.example.com']),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN]),
    ]);
    $credentials = Credentials::fromProfile(configDirectory: $directory);
    $profiled = [];
    $own = [];

    Anthropic::factory()->withCredentials($credentials)->withHttpClient(platformHttp($profiled, platformAnswer()))->make()->messages()->create(platformMessage());
    Anthropic::factory()->withCredentials($credentials)->withWorkspaceId('wrkspc_own')->withBaseUrl('https://api.anthropic.com')->withHttpClient(platformHttp($own, platformAnswer()))->make()->messages()->create(platformMessage());

    // composed: a gateway of your own
    expect((string) sentRequest($profiled)->getUri())->toBe('https://gateway.example.com/v1/messages')
        ->and(sentRequest($profiled)->getHeaderLine('anthropic-workspace-id'))->toBe(WORKSPACE)
        ->and((string) sentRequest($own)->getUri())->toBe('https://api.anthropic.com/v1/messages')
        ->and(sentRequest($own)->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_own');
});

test('a profile file others could change, or a credentials file they could read, says how to fix it', function (int $owner, int $mode, int $forbidden, ?int $user, ?string $refusal) {
    expect(ProfileFile::refusal($owner, $mode, $forbidden, $user, 'chmod go-w'))->toBe($refusal);
})->with([
    'this user\'s config' => [1000, 0100644, 0022, 1000, null],
    'root\'s, as an image or a mounted config has it' => [0, 0100644, 0022, 1000, null],
    'anyone\'s, read by root' => [1000, 0100600, 0077, 0, null],
    'a user there\'s no telling' => [1000, 0100644, 0022, null, null],
    'written by its group' => [1000, 0100664, 0022, 1000, "it belongs to user 1000 with mode 0664, where it has to belong to this process's user (1000) or to root, with none of the bits 0022. Fix: chmod go-w"],
    'root\'s, which this user can\'t change' => [0, 0100640, 0077, 1000, "it belongs to user 0 with mode 0640, where it has to belong to this process's user (1000) or to root, with none of the bits 0077. Fix: chmod go-w as root, or copy it to a file of this user's own:"],
    'read by root with the wrong bits' => [1000, 0100666, 0022, 0, "it belongs to user 1000 with mode 0666, where it has to belong to this process's user (0) or to root, with none of the bits 0022. Fix: chmod go-w"],
    'another user\'s' => [1001, 0100644, 0022, 1000, "it belongs to user 1001 with mode 0644, where it has to belong to this process's user (1000) or to root, with none of the bits 0022. Fix: chown 1000"],
]);

test('an unsafe profile is refused wherever it\'s read, the active one too', function () {
    $exchanges = [];
    $login = [
        'active_config' => 'ci',
        'configs/ci.json' => json_encode(['authentication' => ['type' => 'user_oauth', 'client_id' => 'client-id']]),
        'credentials/ci.json' => json_encode(['access_token' => ACCESS_TOKEN, 'refresh_token' => 'refresh-1', 'expires_at' => time() + 3600]),
    ];
    $refused = function (string $path, int $mode) use ($login, &$exchanges): Closure {
        $directory = configDirectory($login);
        chmod("{$directory}/{$path}", $mode);

        return fn () => Credentials::fromProfile(null, $directory, platformHttp($exchanges));
    };
    // changed after the client was built: read again on every call
    $directory = configDirectory($login);
    $provider = Credentials::fromProfile(null, $directory, platformHttp($exchanges))->provider();
    chmod("{$directory}/credentials/ci.json", 0644);
    // no config directory named, where any other failure of the active profile is passed over
    $home = configDirectory(['.config/anthropic/configs/default.json' => $login['configs/ci.json']]);
    chmod("{$home}/.config/anthropic/configs/default.json", 0666);
    $active = fn () => withHomeProfiles($home, fn (): ?Credentials => Credentials::fromEnvironment());

    expect($refused('active_config', 0666))->toThrow(UnsafeFileException::class, 'active_config is refused')
        ->and($refused('configs/ci.json', 0664))->toThrow(UnsafeFileException::class, 'Fix: chmod go-w')
        ->and($refused('credentials/ci.json', 0640))->toThrow(UnsafeFileException::class, 'Fix: chmod 600')
        ->and(fn () => $provider->fetchToken())->toThrow(UnsafeFileException::class, 'credentials/ci.json is refused')
        ->and($active)->toThrow(UnsafeFileException::class, 'configs/default.json is refused');
})->skipOnWindows();

test('the active profile is the one active_config names, and an identity token comes from the variable a profile names', function () {
    $exchanges = [];
    $federated = fn (string $rule, array $identity): string => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => $rule, 'identity_token' => $identity], 'organization_id' => ORGANIZATION]);
    $directory = configDirectory([
        'active_config' => "ci\n",
        // composed: a variable of the pipeline's own
        'configs/ci.json' => $federated('fdrl_ci', ['source' => 'env', 'env_var' => 'CI_JOB_JWT']),
        'configs/default.json' => $federated('fdrl_default', ['source' => 'literal', 'token' => IDENTITY_TOKEN]),
    ]);

    $http = platformHttp($exchanges, tokenAnswer());

    withPlatformEnvironment(['CI_JOB_JWT' => 'ci-identity-token', 'ANTHROPIC_IDENTITY_TOKEN' => 'other-identity-token'], fn (): AccessToken => Credentials::fromProfile(null, $directory, $http)->provider()->fetchToken());

    expect(sentJson($exchanges))->toMatchArray(['federation_rule_id' => 'fdrl_ci', 'assertion' => 'ci-identity-token']);
});

test('the federation variables\' exchange names the workspace, and takes the file before the token itself', function () {
    $exchanges = [];
    $http = platformHttp($exchanges, tokenAnswer());
    $directory = configDirectory(['token' => 'identity-token-in-a-file']);

    withPlatformEnvironment([
        'ANTHROPIC_FEDERATION_RULE_ID' => FEDERATION_RULE,
        'ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION,
        'ANTHROPIC_IDENTITY_TOKEN_FILE' => "{$directory}/token",
        'ANTHROPIC_IDENTITY_TOKEN' => IDENTITY_TOKEN,
        'ANTHROPIC_WORKSPACE_ID' => WORKSPACE,
    ], fn (): AccessToken => Credentials::fromEnvironment($http)->provider()->fetchToken());

    expect(sentJson($exchanges))->toMatchArray(['assertion' => 'identity-token-in-a-file', 'workspace_id' => WORKSPACE]);
});

test('a user login profile without a client ID reads the token another process keeps current', function () {
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth']]),
        'credentials/default.json' => json_encode(['access_token' => ACCESS_TOKEN]),
        'active_config' => "default\n",
    ]);

    $provider = Credentials::fromProfile(configDirectory: $directory)->provider();
    $first = $provider->fetchToken();
    file_put_contents("{$directory}/credentials/default.json", json_encode(['access_token' => 'sk-ant-oat01-rotated']));
    $provider->invalidate();

    expect($first->token())->toBe(ACCESS_TOKEN)
        ->and($provider->fetchToken()->token())->toBe('sk-ant-oat01-rotated');
});

test('a named profile that is missing throws, a profile name can\'t be a path, and the active profile is quietly absent', function () {
    $directory = configDirectory(['active_config' => 'missing']);

    expect(fn () => Credentials::fromProfile('production', $directory))->toThrow(InvalidArgumentException::class, 'The profile production is missing')
        ->and(fn () => Credentials::fromProfile('../production', $directory))->toThrow(InvalidArgumentException::class, "can't hold a path")
        ->and(Credentials::fromProfile(configDirectory: $directory))->toBeNull();
});

test('the credentials resolve in the official order', function () {
    $directory = configDirectory([
        'environment-token' => 'environment-identity-token',
        'configs/named.json' => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => 'fdrl_named', 'identity_token' => ['source' => 'literal', 'token' => 'named-identity-token']], 'organization_id' => ORGANIZATION]),
        'configs/default.json' => json_encode(['authentication' => ['type' => 'oidc_federation', 'federation_rule_id' => 'fdrl_active', 'identity_token' => ['source' => 'literal', 'token' => 'active-identity-token']], 'organization_id' => ORGANIZATION]),
    ]);
    $sources = [
        'ANTHROPIC_API_KEY' => 'sk-ant-api-key',
        'ANTHROPIC_AUTH_TOKEN' => 'sk-ant-oat01-auth-token',
        'ANTHROPIC_PROFILE' => 'named',
        'ANTHROPIC_FEDERATION_RULE_ID' => 'fdrl_environment',
    ];
    $federation = ['ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION, 'ANTHROPIC_SERVICE_ACCOUNT_ID' => SERVICE_ACCOUNT, 'ANTHROPIC_IDENTITY_TOKEN_FILE' => "{$directory}/environment-token", 'ANTHROPIC_CONFIG_DIR' => $directory];
    $winners = [];

    // each source removed in turn: the next one in the order wins
    foreach (array_keys($sources) as $removed => $name) {
        $environment = [...array_slice($sources, $removed, null, true), ...$federation];
        $winners[] = withPlatformEnvironment($environment, function () {
            $headers = headersOf(Anthropic::fromEnvironment());

            if (isset($headers['x-api-key'])) {
                return 'api key';
            }

            if (isset($headers['Authorization'])) {
                return 'auth token';
            }

            $exchanges = [];
            Credentials::fromEnvironment(platformHttp($exchanges, tokenAnswer()))->provider()->fetchToken();

            return sentJson($exchanges)['federation_rule_id'];
        });
    }

    $winners[] = withPlatformEnvironment(['ANTHROPIC_CONFIG_DIR' => $directory], function () {
        $exchanges = [];
        Credentials::fromEnvironment(platformHttp($exchanges, tokenAnswer()))->provider()->fetchToken();

        return sentJson($exchanges)['federation_rule_id'];
    });

    expect($winners)->toBe(['api key', 'auth token', 'fdrl_named', 'fdrl_environment', 'fdrl_active']);
});

test('the federation variables go with the rule, the organization and an identity token, ahead of a login on disk', function () {
    $exchanges = [];
    // someone's own login, which the variables come before
    $directory = configDirectory([
        'configs/default.json' => json_encode(['authentication' => ['type' => 'user_oauth'], 'workspace_id' => WORKSPACE]),
        'credentials/default.json' => json_encode(['access_token' => 'sk-ant-oat01-login']),
    ]);
    $variables = ['ANTHROPIC_FEDERATION_RULE_ID' => FEDERATION_RULE, 'ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION, 'ANTHROPIC_IDENTITY_TOKEN' => IDENTITY_TOKEN, 'ANTHROPIC_CONFIG_DIR' => $directory];

    $http = platformHttp($exchanges, tokenAnswer());
    $credentials = withPlatformEnvironment($variables, fn () => Credentials::fromEnvironment($http));

    // no service account: the rule names it
    expect($credentials->provider()->fetchToken()->token())->toBe(ACCESS_TOKEN)
        ->and($credentials->headers())->toBe([])
        ->and(sentJson($exchanges))->toBe(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => IDENTITY_TOKEN, 'federation_rule_id' => FEDERATION_RULE, 'organization_id' => ORGANIZATION]);
});

test('fromEnvironment() says what to set without any credential', function (array $partial) {
    $variables = [...$partial, 'ANTHROPIC_CONFIG_DIR' => configDirectory([])];

    expect(withPlatformEnvironment($variables, fn () => Credentials::fromEnvironment()))->toBeNull()
        ->and(fn () => withPlatformEnvironment($variables, fn () => Anthropic::fromEnvironment()))
        ->toThrow(InvalidArgumentException::class, 'Set ANTHROPIC_API_KEY or ANTHROPIC_AUTH_TOKEN, a profile or the workload identity federation variables');
})->with([
    'nothing' => [[]],
    'no identity token' => [['ANTHROPIC_FEDERATION_RULE_ID' => FEDERATION_RULE, 'ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION, 'ANTHROPIC_SERVICE_ACCOUNT_ID' => SERVICE_ACCOUNT]],
    'no organization' => [['ANTHROPIC_FEDERATION_RULE_ID' => FEDERATION_RULE, 'ANTHROPIC_SERVICE_ACCOUNT_ID' => SERVICE_ACCOUNT, 'ANTHROPIC_IDENTITY_TOKEN' => IDENTITY_TOKEN]],
    'no rule' => [['ANTHROPIC_ORGANIZATION_ID' => ORGANIZATION, 'ANTHROPIC_SERVICE_ACCOUNT_ID' => SERVICE_ACCOUNT, 'ANTHROPIC_IDENTITY_TOKEN' => IDENTITY_TOKEN]],
]);

test('the profiles live in APPDATA on Windows and under the home directory elsewhere', function () {
    $location = DIRECTORY_SEPARATOR === '\\' ? 'Anthropic' : '.config/anthropic';
    $home = configDirectory([
        "{$location}/configs/default.json" => json_encode(['authentication' => ['type' => 'user_oauth']]),
        "{$location}/credentials/default.json" => json_encode(['access_token' => ACCESS_TOKEN]),
    ]);

    expect(withHomeProfiles($home, fn (): ?string => Credentials::fromProfile()?->provider()->fetchToken()->token()))->toBe(ACCESS_TOKEN);
});

test('Vertex sends once more with another token after a 401, and keeps its own when there\'s none', function () {
    $credentials = new class implements FetchAuthTokenInterface
    {
        public int $fetched = 0;

        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            if (++$this->fetched === 3) {
                throw new RuntimeException('The metadata server answered 500.');
            }

            return ['access_token' => "adc-token-{$this->fetched}", 'expires_in' => 3600];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }
    };
    $history = [];
    $refused = fn (): Response => new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}');
    $client = platformClient(new Vertex(region: 'global', project: 'MY_PROJECT_ID', credentials: $credentials), $history,
        $refused(),
        platformAnswer(),
        $refused(),
        platformAnswer(),
    );

    $client->messages()->create(platformMessage());

    expect(sentRequest($history)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-1')
        ->and(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-2')
        ->and(fn () => $client->messages()->create(platformMessage()))->toThrow(AuthenticationException::class, 'invalid token');

    $client->messages()->create(platformMessage());

    expect(sentRequest($history, 3)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-2');
});

test('Google Cloud sends once more with another token after a 401, and a token endpoint out of reach is retried', function () {
    $credentials = new class implements FetchAuthTokenInterface
    {
        public int $fetched = 0;

        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            // the first fetch can't reach the metadata server, nor the one after the 401
            if (in_array(++$this->fetched, [1, 3], true)) {
                throw new ConnectException('Connection refused', new Request('GET', 'http://metadata.google.internal'));
            }

            return ['access_token' => "adc-token-{$this->fetched}", 'expires_in' => 3600];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }
    };
    $history = [];
    $client = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', credentials: $credentials), $history,
        new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}'),
        new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}'),
        platformAnswer(),
    );

    $client->messages()->create(platformMessage());

    // the retry sends the kept token, then another
    expect(array_map(fn (int $index): string => sentRequest($history, $index)->getHeaderLine('Authorization'), [0, 1, 2]))
        ->toBe(['Bearer adc-token-2', 'Bearer adc-token-2', 'Bearer adc-token-4'])
        ->and($history)->toHaveCount(3);
});

/**
 * Google credentials that answer each fetch in turn: a token's seconds to live, an exception, or what a closure gives.
 */
function googleAnswers(int|Throwable|Closure ...$answers): FetchAuthTokenInterface
{
    return new class($answers) implements FetchAuthTokenInterface
    {
        public int $fetched = 0;

        /**
         * @param  list<int|Throwable|Closure>  $answers
         */
        public function __construct(private readonly array $answers) {}

        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            $answer = $this->answers[$this->fetched++];
            $answer = $answer instanceof Closure ? $answer() : $answer;

            return $answer instanceof Throwable ? throw $answer : ['access_token' => "adc-token-{$this->fetched}", 'expires_in' => $answer];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }
    };
}

/**
 * What a user's credentials send Google's token endpoint, a client secret in a header too.
 */
function googleTokenRequest(): Request
{
    return new Request('POST', 'https://oauth2.googleapis.com/token', ['Authorization' => 'Basic google-client-secret'], 'grant_type=refresh_token&refresh_token=1%2F%2Fgoogle-refresh-token&client_secret=google-client-secret');
}

/**
 * Guzzle's exception for a refused token request, the answer's body in its message, as google/auth's client has it.
 */
function googleRefusal(int $status, ?string $body = null): Throwable
{
    // composed: Google's token error
    $body ??= '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}';
    $response = new Response($status, ['Content-Type' => 'application/json'], $body);

    return $status >= 500 ? new ServerException("Server error: {$body}", googleTokenRequest(), $response) : new ClientException("Client error: {$body}", googleTokenRequest(), $response);
}

test('a Google token goes on until its last 30 seconds while another can\'t be had, asked for every 10 seconds', function () {
    [$sent, $fetched] = withPlatformTime(function (Closure $wait): array {
        $credentials = googleAnswers(200, googleRefusal(503), googleRefusal(503), 3600);
        $history = [];
        $client = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', credentials: $credentials), $history, ...array_map(fn (): Response => platformAnswer(), range(1, 5)));
        $fetched = [];

        // within the five minutes: the second call asks for another, the third doesn't, and the ones 11 seconds apart do
        foreach ([0, 0, 0, 11, 11] as $seconds) {
            $wait($seconds);
            $client->messages()->create(platformMessage());
            $fetched[] = $credentials->fetched;
        }

        return [array_map(fn (int $index): string => sentRequest($history, $index)->getHeaderLine('Authorization'), range(0, 4)), $fetched];
    });

    expect($sent)->toBe(['Bearer adc-token-1', 'Bearer adc-token-1', 'Bearer adc-token-1', 'Bearer adc-token-1', 'Bearer adc-token-4'])
        ->and($fetched)->toBe([1, 2, 2, 3, 4]);
});

test('a Google token in its last 30 seconds isn\'t sent when another can\'t be had, nor one a slow failure left there', function (int $left, int $slow) {
    withPlatformTime(function (Closure $wait) use ($left, $slow): void {
        $history = [];
        $credentials = googleAnswers($left, function () use ($wait, $slow): Throwable {
            $wait($slow);

            return googleRefusal(503);
        });
        $client = platformClient(new GoogleCloud(project: 'my-project-id', workspaceId: 'wrkspc_01AbCdEf23GhIj', credentials: $credentials), $history, platformAnswer(), platformAnswer());
        $client->messages()->create(platformMessage());

        expect(fn () => $client->messages()->create(platformMessage()))->toThrow(OAuthException::class, 'Google gave no access token: status 503');
    });
})->with(['in them already' => [20, 0], 'after 20 seconds without an answer' => [45, 20]]);

test('Google\'s refusal has its status and the error it names, and nothing of what was sent', function (Throwable $failure, string $class, ?int $status, string $message) {
    $history = [];
    $client = platformClient(new Vertex(region: 'global', project: 'MY_PROJECT_ID', credentials: googleAnswers(...array_fill(0, 3, $failure))), $history);

    try {
        $client->messages()->create(platformMessage());
        $exception = null;
    } catch (OAuthException|ConnectionException $exception) {
    }

    $cause = $exception?->getPrevious();
    $sent = $cause instanceof ConnectException ? $cause->getRequest() : null;

    expect($exception)->toBeInstanceOf($class)
        ->and($exception->statusCode ?? null)->toBe($status)
        ->and($exception?->getMessage())->toBe($message)
        ->and($cause === null || $sent !== null)->toBeTrue()
        ->and((string) $sent?->getBody())->toBe('')
        ->and($sent?->hasHeader('Authorization') ?? false)->toBeFalse()
        ->and($history)->toBe([]);
})->with([
    'refused' => [fn () => googleRefusal(400), OAuthException::class, 400, 'Google gave no access token: status 400: invalid_grant Token has been expired or revoked.'],
    // composed: an impersonated service account's refusal, by Google's API
    'refused by an API' => [fn () => googleRefusal(403, '{"error":{"code":403,"message":"Permission denied on resource.","status":"PERMISSION_DENIED"}}'), OAuthException::class, 403, 'Google gave no access token: status 403: PERMISSION_DENIED Permission denied on resource.'],
    // composed: echoes of the request
    'a gateway that echoes the request' => [fn () => googleRefusal(502, 'Bad gateway: '.googleTokenRequest()->getBody()), OAuthException::class, 502, 'Google gave no access token: status 502'],
    'an error about what else was sent' => [fn () => googleRefusal(400, '{"error":"invalid_request","error_description":"unknown grant refresh_token"}'), OAuthException::class, 400, 'Google gave no access token: status 400: invalid_request unknown grant refresh_token'],
    'an error that does' => [fn () => googleRefusal(400, '{"error":"invalid_request","error_description":"bad 1//google-refresh-token or 1%2F%2Fgoogle-refresh-token"}'), OAuthException::class, 400, 'Google gave no access token: status 400: invalid_request bad ******** or ********'],
    'out of reach' => [fn () => new ConnectException('Connection refused', googleTokenRequest()), ConnectionException::class, null, 'Google gave no access token: Connection refused'],
    'cut off' => [fn () => new RequestException('Connection reset', googleTokenRequest()), ConnectionException::class, null, 'Google gave no access token: Connection reset'],
    // cURL's error for a body shorter than its headers said, which Guzzle gives the response
    'cut off after its headers' => [fn () => new RequestException('transfer closed', googleTokenRequest(), new Response(200)), ConnectionException::class, null, 'Google gave no access token: transfer closed'],
]);

test('a project Google can\'t name says so', function () {
    $credentials = new class implements FetchAuthTokenInterface, ProjectIdProviderInterface
    {
        public function fetchAuthToken(?callable $httpHandler = null): array
        {
            return ['access_token' => 'adc-token', 'expires_in' => 3600];
        }

        public function getCacheKey(): ?string
        {
            return null;
        }

        public function getLastReceivedToken(): ?array
        {
            return null;
        }

        public function getProjectId(?callable $httpHandler = null): string
        {
            throw googleRefusal(403, '{"error":{"code":403,"message":"Permission denied on resource.","status":"PERMISSION_DENIED"}}');
        }
    };

    expect(fn () => new Vertex(region: 'global', credentials: $credentials))->toThrow(OAuthException::class, 'Google gave no project ID (pass the project yourself): status 403: PERMISSION_DENIED');
});

test('after a 401, a refused Google token request gives the API\'s error, and one to try later is thrown', function (int $status, string $class, string $message) {
    $history = [];
    $refused = new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid token"}}');
    $client = platformClient(new Vertex(region: 'global', project: 'MY_PROJECT_ID', credentials: googleAnswers(3600, googleRefusal($status), googleRefusal($status))), $history, $refused, platformAnswer());

    expect(fn () => $client->messages()->create(platformMessage()))->toThrow($class, $message);

    // the token stays
    $client->messages()->create(platformMessage());

    expect(sentRequest($history, 1)->getHeaderLine('Authorization'))->toBe('Bearer adc-token-1');
})->with([
    [400, AuthenticationException::class, 'invalid token'],
    [429, OAuthException::class, 'Google gave no access token'],
    [503, OAuthException::class, 'Google gave no access token'],
]);
