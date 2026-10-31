<?php

declare(strict_types=1);

namespace Anthropic\Contracts;

use Anthropic\ValueObjects\AccessToken;

/**
 * Gives the OAuth access token a request authenticates with. Asking again is how it's refreshed: a provider that
 * exchanges a token gives a new one each call, and a `TokenCache` in front of it keeps one until it nears its expiry.
 */
interface TokenProviderContract
{
    public function fetchToken(): AccessToken;
}
