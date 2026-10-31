<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * One resend after a 401 with a token that was kept: the kept token dropped and a fresh one fetched, as the official
 * SDKs do for OAuth credentials. Only when the body rewinds, and once per attempt.
 *
 * @internal
 */
class Unauthorized
{
    /**
     * @param  Closure(RequestInterface): ResponseInterface  $send  the request sent with a token fetched now
     * @param  Closure(): void  $invalidate  drops the kept token
     */
    public static function retryOnce(RequestInterface $request, Closure $send, Closure $invalidate): ResponseInterface
    {
        $response = $send($request);

        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        // the refused token goes, so the next request fetches another even when this one can't be sent again
        $invalidate();

        $body = $request->getBody();

        if (! $body->isSeekable()) {
            return $response;
        }

        // a streamed response holds its connection until its body closes
        $response->getBody()->close();
        $body->rewind();

        return $send($request);
    }
}
