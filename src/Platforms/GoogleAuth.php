<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OAuthException;
use Closure;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\ProjectIdProviderInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Http\Discovery\Psr17Factory;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The suggested `google/auth` package's part: the given credentials or the application default ones (scope
 * `cloud-platform`), each token kept until five minutes before it expires, and until its last 30 seconds while another
 * can't be had, asked for again every 10 seconds, as `TokenCache` does. Guzzle's exceptions never leave here: the request
 * they hold carries a refresh token or a signed assertion. Every reference to the package is here, so `GoogleCloud` loads
 * without it when a token provider is given.
 *
 * @internal
 */
class GoogleAuth
{
    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    private const REFRESH_SECONDS = 300;

    private const MANDATORY_SECONDS = 30;

    private const RETRY_SECONDS = 10;

    /**
     * The fields of a token request that no message may hold.
     */
    private const SECRET_FIELDS = ['refresh_token', 'client_secret', 'assertion', 'subject_token', 'actor_token'];

    private ?FetchAuthTokenInterface $credentials;

    private ?string $token = null;

    private ?int $expiresAt = null;

    /**
     * No fetch before this time while the kept token still works, after one failed.
     */
    private int $retryAt = 0;

    public function __construct(?object $credentials = null)
    {
        if (! interface_exists(FetchAuthTokenInterface::class)) {
            throw new RuntimeException('Claude Models on Google Cloud needs the google/auth package for its credentials: run `composer require google/auth`, or pass a token provider.');
        }

        if ($credentials !== null && ! $credentials instanceof FetchAuthTokenInterface) {
            throw new InvalidArgumentException('Google credentials implement '.FetchAuthTokenInterface::class.'.');
        }

        $this->credentials = $credentials;
    }

    /**
     * An access token, fetched again when none is kept or it expires within five minutes; the kept one while that fails,
     * until its last 30 seconds.
     */
    public function token(): string
    {
        $kept = $this->token;
        $left = $this->expiresAt === null ? PHP_INT_MAX : $this->expiresAt - time();

        if ($kept !== null && ($left > self::REFRESH_SECONDS || ($left > self::MANDATORY_SECONDS && time() < $this->retryAt))) {
            return $kept;
        }

        try {
            return $this->fetch();
        } catch (Throwable $exception) {
            // measured again: a token endpoint that never answers can take longer than the token had left
            if ($kept === null || ($this->expiresAt !== null && $this->expiresAt - time() <= self::MANDATORY_SECONDS)) {
                throw $exception;
            }

            $this->retryAt = time() + self::RETRY_SECONDS;

            return $kept;
        }
    }

    /**
     * Fetches another token after the API refused the one given, and says whether there's one; the refused one stays
     * when the fetch fails, since a 401 isn't always about the token.
     *
     * @throws ConnectionException when the token endpoint is out of reach, which the client's retries take up
     * @throws OAuthException when it says to try later
     */
    public function renew(#[SensitiveParameter] string $refused): bool
    {
        if ($this->token !== null && $this->token !== $refused) {
            return true;
        }

        try {
            return $this->fetch() !== $refused;
        } catch (Throwable $exception) {
            $later = $exception instanceof ConnectionException
                || ($exception instanceof OAuthException && ($exception->statusCode === 429 || $exception->statusCode >= 500));

            return $later ? throw $exception : false;
        }
    }

    /**
     * The credentials' project, when they name one.
     */
    public function projectId(): ?string
    {
        $credentials = $this->credentials();
        $project = $credentials instanceof ProjectIdProviderInterface ? self::guarded('project ID (pass the project yourself)', fn (): mixed => $credentials->getProjectId()) : null;

        return is_string($project) && $project !== '' ? $project : null;
    }

    /**
     * Another access token, kept.
     */
    private function fetch(): string
    {
        $fetched = self::guarded('access token', fn (): array => $this->credentials()->fetchAuthToken());
        $token = $fetched['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('The Google credentials gave no access token.');
        }

        // A service account's or a user's token comes with `expires_in` only; the metadata server's with `expires_at`.
        $expiresAt = $fetched['expires_at'] ?? null;
        $expiresIn = $fetched['expires_in'] ?? null;

        $this->token = $token;
        $this->expiresAt = match (true) {
            is_numeric($expiresAt) => (int) $expiresAt,
            is_numeric($expiresIn) => time() + (int) $expiresIn,
            default => null,
        };

        return $token;
    }

    private function credentials(): FetchAuthTokenInterface
    {
        return $this->credentials ??= ApplicationDefaultCredentials::getCredentials(self::SCOPE);
    }

    /**
     * What the package answers, Guzzle's exceptions turned into this client's, neither chained: a refusal is an
     * `OAuthException` with its status, and no answer, or one cut off, a `ConnectionException`, which the client's retries
     * take up, its request without its headers and body.
     *
     * @template TResult
     *
     * @param  string  $wanted  what Google was asked for, for the message
     * @param  Closure(): TResult  $call
     * @return TResult
     */
    private static function guarded(string $wanted, Closure $call): mixed
    {
        try {
            return $call();
        } catch (NetworkExceptionInterface|RequestException $exception) {
            $request = $exception->getRequest();
            // Guzzle 8 gives the method only to an exception that has a response
            $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;

            // Guzzle attaches the response whose body was cut off, whatever its status
            if ($response instanceof ResponseInterface && $response->getStatusCode() >= 400) {
                throw new OAuthException($response->getStatusCode(), "Google gave no {$wanted}: status {$response->getStatusCode()}".self::reason($request, $response));
            }

            throw new ConnectionException(new ConnectException("Google gave no {$wanted}: {$exception->getMessage()}", (new Psr17Factory)->createRequest($request->getMethod(), $request->getUri()->withUserInfo(''))));
        }
    }

    /**
     * The error a refusal's body names, never the body itself, which can echo the request: `invalid_grant` and its
     * description from the token endpoint, or a Google API's status and message. What was sent is masked in it.
     */
    private static function reason(RequestInterface $request, ResponseInterface $response): string
    {
        $decoded = json_decode((string) $response->getBody(), true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $named = is_array($error) ? [$error['status'] ?? null, $error['message'] ?? null] : [$error, is_array($decoded) ? ($decoded['error_description'] ?? null) : null];
        $reason = implode(' ', array_filter($named, fn (mixed $part): bool => is_string($part) && $part !== ''));

        // a form, but for a Google API's JSON
        parse_str((string) $request->getBody(), $sent);

        foreach (array_intersect_key($sent, array_flip(self::SECRET_FIELDS)) as $value) {
            $reason = is_string($value) && $value !== '' ? str_replace([$value, rawurlencode($value), urlencode($value)], '********', $reason) : $reason;
        }

        return $reason === '' ? '' : ": {$reason}";
    }
}
