<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\Exceptions\RetryableException;
use Throwable;

/**
 * Which failures of a request are worth another try, for the loops that go on through them: `follow()` and a session tool
 * runner.
 *
 * @internal
 */
class SessionFailure
{
    /**
     * The seconds to wait before another try, 0 when the API asked for none; null when it answered and won't change its mind.
     */
    public static function wait(Throwable $exception): ?int
    {
        return match (true) {
            // no answer
            $exception instanceof ConnectionException, $exception instanceof RetryableException => 0,
            // a token that couldn't be had now can be later, as the credentials themselves go by
            $exception instanceof OAuthException => $exception->statusCode === 0 || self::isPassing($exception->statusCode) ? 0 : null,
            $exception instanceof ErrorException => self::isRefused($exception) ? null : $exception->getRetryAfter() ?? 0,
            default => null,
        };
    }

    private static function isRefused(ErrorException $exception): bool
    {
        // a 429 every retry gets until the month is over
        if ($exception->getErrorCode() === 'enforced_spend_limit_reached') {
            return true;
        }

        $status = $exception->getStatusCode();

        // an `error` event in a stream, whose status is 200, is no answer
        return $status >= 300 && ! self::isPassing($status) && ! in_array($status, [408, 409], true);
    }

    private static function isPassing(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }
}
