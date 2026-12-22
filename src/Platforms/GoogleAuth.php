<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\InvalidArgumentException;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\ProjectIdProviderInterface;
use GuzzleHttp\Exception\ConnectException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The suggested `google/auth` package's part: the given credentials or the application default ones (scope
 * `cloud-platform`), each token kept until five minutes before it expires. Every reference to the package is here, so
 * `GoogleCloud` loads without it when a token provider is given.
 *
 * @internal
 */
class GoogleAuth
{
    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    private const REFRESH_SECONDS = 300;

    private ?FetchAuthTokenInterface $credentials;

    private ?string $token = null;

    private ?int $expiresAt = null;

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
     * An access token, fetched again when none is kept or it expires within five minutes.
     */
    public function token(): string
    {
        if ($this->token !== null && ($this->expiresAt === null || $this->expiresAt > time() + self::REFRESH_SECONDS)) {
            return $this->token;
        }

        try {
            $fetched = $this->credentials()->fetchAuthToken();
        } catch (ConnectException $exception) {
            // unreachable token endpoint or metadata server: the client's retries take it up
            throw new ConnectionException($exception);
        }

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

    /**
     * Fetches another token after the API refused the one given, and says whether there's one; the refused one stays
     * when the fetch fails, since a 401 isn't always about the token.
     *
     * @throws ConnectionException when the token endpoint is out of reach, which the client's retries take up
     */
    public function renew(#[SensitiveParameter] string $refused): bool
    {
        if ($this->token !== null && $this->token !== $refused) {
            return true;
        }

        $kept = [$this->token, $this->expiresAt];
        [$this->token, $this->expiresAt] = [null, null];

        try {
            return $this->token() !== $refused;
        } catch (Throwable $exception) {
            [$this->token, $this->expiresAt] = $kept;

            return $exception instanceof ConnectionException ? throw $exception : false;
        }
    }

    /**
     * The credentials' project, when they name one.
     */
    public function projectId(): ?string
    {
        $credentials = $this->credentials();
        $project = $credentials instanceof ProjectIdProviderInterface ? $credentials->getProjectId() : null;

        return is_string($project) && $project !== '' ? $project : null;
    }

    private function credentials(): FetchAuthTokenInterface
    {
        return $this->credentials ??= ApplicationDefaultCredentials::getCredentials(self::SCOPE);
    }
}
