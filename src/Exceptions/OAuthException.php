<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use Exception;
use Throwable;

/**
 * A token exchange or refresh at `POST /v1/oauth/token` that failed: refused, with its status and the error the body
 * named (only its `error`, `error_description` and `error_uri`, or the body's first 256 characters), or status 0 when
 * no answer came back; never a token or an assertion. The Google platforms throw it too, when Google refuses a token.
 */
class OAuthException extends Exception
{
    public function __construct(
        public readonly int $statusCode,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
