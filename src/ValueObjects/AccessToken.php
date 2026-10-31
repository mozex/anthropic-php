<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects;

use SensitiveParameter;
use SensitiveParameterValue;

/**
 * An OAuth access token (`sk-ant-oat01-...`) and when it expires. The token is held as a `SensitiveParameterValue`, so
 * a dump of a client never shows it.
 */
class AccessToken
{
    private readonly SensitiveParameterValue $token;

    /**
     * @param  int|null  $expiresAt  the Unix time it expires, or null for none known
     */
    public function __construct(
        #[SensitiveParameter] string $token,
        public readonly ?int $expiresAt = null,
    ) {
        $this->token = new SensitiveParameterValue($token);
    }

    public function token(): string
    {
        /** @var string */
        return $this->token->getValue();
    }

    /**
     * Whether it has expired, or will within the seconds given.
     */
    public function isExpired(int $withinSeconds = 0): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= time() + $withinSeconds;
    }
}
