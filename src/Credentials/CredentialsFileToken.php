<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\ValueObjects\AccessToken;
use RuntimeException;

/**
 * A `user_oauth` profile without a `client_id`: the access token another process keeps current (the `ant` CLI's
 * login), read from the profile's credentials file on every call (the official SDK's `ExternallyRotatedToken`).
 *
 * @internal
 */
class CredentialsFileToken implements TokenProviderContract
{
    public function __construct(private readonly string $path) {}

    public function fetchToken(): AccessToken
    {
        $data = ProfileFile::secret($this->path);
        $token = $data['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException("The credentials file {$this->path} has no access_token.");
        }

        return new AccessToken($token, Profiles::expiresAt($data));
    }
}
