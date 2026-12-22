<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * One resend after a 401, with another token, as the official SDKs do for OAuth credentials: only when there's another
 * and the body rewinds, and once per attempt. Otherwise the API's own answer goes back, so its error is what's seen.
 *
 * @internal
 */
class Unauthorized
{
    /**
     * @template TToken
     *
     * @param  Closure(): TToken  $fetch  the token to send now
     * @param  Closure(RequestInterface, TToken): ResponseInterface  $send
     * @param  Closure(TToken): bool  $renew  replaces the token the API refused, and says whether there's another
     */
    public static function retryOnce(RequestInterface $request, Closure $fetch, Closure $send, Closure $renew): ResponseInterface
    {
        $token = $fetch();
        $response = $send($request, $token);

        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        $body = $request->getBody();

        // another token is asked for even when this request can't be sent again, so the next one has it
        if (! $renew($token) || ! $body->isSeekable()) {
            return $response;
        }

        // a streamed response holds its connection until its body closes
        $response->getBody()->close();
        $body->rewind();

        return $send($request, $fetch());
    }
}
