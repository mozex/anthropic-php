<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\ValueObjects\AccessToken;
use Throwable;

/**
 * Keeps a provider's token on the workload identity guide's two-tier schedule, so a token exchange runs once per token
 * rather than once per request: past the advisory point (two minutes before it expires, or half its life when that's
 * later) it asks for another, and keeps serving the one it has if that fails, asking again 10 seconds later; within the
 * last 30 seconds a failure is thrown. `invalidate()` drops it, after the API refused it.
 *
 * The token lives in the object. To share it between processes, extend this class and keep it in a store of yours
 * through `kept()`, `keep()` and `invalidate()`; the schedule stays this class's.
 */
class TokenCache implements TokenProviderContract
{
    final protected const ADVISORY_SECONDS = 120;

    final protected const MANDATORY_SECONDS = 30;

    /**
     * How long a failed refresh before the last 30 seconds waits before the next one.
     */
    final protected const RETRY_SECONDS = 10;

    private readonly TokenProviderContract $provider;

    private ?AccessToken $token = null;

    /**
     * When the kept token was fetched, for its half-life.
     */
    private int $fetchedAt = 0;

    /**
     * No refresh before this time, after one failed.
     */
    private int $retryAt = 0;

    public function __construct(TokenProviderContract $provider)
    {
        // one schedule: a cache around another would hold a token the outer one dropped (a subclass keeps its own store)
        $this->provider = $provider instanceof self && $provider::class === self::class ? $provider->provider : $provider;
    }

    /**
     * The provider asked for each new token.
     */
    public function provider(): TokenProviderContract
    {
        return $this->provider;
    }

    public function fetchToken(): AccessToken
    {
        [$token, $fetchedAt] = $this->kept() ?? [null, 0];

        if ($token === null || $this->expiring($token)) {
            return $this->refresh();
        }

        if (! $this->due($token, $fetchedAt) || $this->now() < $this->retryAt) {
            return $token;
        }

        try {
            return $this->refresh();
        } catch (Throwable) {
            // the endpoint out of reach while the kept token still has its last 30 seconds and more: keep using it
            $this->retryAt = $this->now() + self::RETRY_SECONDS;

            return $token;
        }
    }

    /**
     * Drops the kept token, so the next call asks the provider.
     */
    public function invalidate(): void
    {
        $this->token = null;
    }

    /**
     * The kept token and the Unix time it was fetched; null when none is kept.
     *
     * @return array{0: AccessToken, 1: int}|null
     */
    protected function kept(): ?array
    {
        return $this->token === null ? null : [$this->token, $this->fetchedAt];
    }

    /**
     * Keeps the token the provider just gave, fetched at the time given.
     */
    protected function keep(AccessToken $token, int $fetchedAt): void
    {
        $this->token = $token;
        $this->fetchedAt = $fetchedAt;
    }

    /**
     * A new token from the provider, kept.
     */
    protected function refresh(): AccessToken
    {
        $token = $this->provider->fetchToken();
        $this->keep($token, $this->now());

        return $token;
    }

    /**
     * Whether the token is within its last 30 seconds, when it's no longer sent.
     */
    protected function expiring(AccessToken $token): bool
    {
        return $token->expiresAt !== null && $this->now() >= $token->expiresAt - self::MANDATORY_SECONDS;
    }

    /**
     * Whether the token is past its advisory point, when another is asked for.
     */
    protected function due(AccessToken $token, int $fetchedAt): bool
    {
        return $token->expiresAt !== null
            && $this->now() >= max($token->expiresAt - self::ADVISORY_SECONDS, $fetchedAt + intdiv($token->expiresAt - $fetchedAt, 2));
    }

    /**
     * The current Unix time.
     */
    protected function now(): int
    {
        return time();
    }
}
