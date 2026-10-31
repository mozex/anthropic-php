<?php

declare(strict_types=1);

namespace Anthropic;

/**
 * Reads the environment the way the official SDKs do: `$_ENV`, then `$_SERVER`, then the process, the first non-blank
 * value, trimmed. Only the `fromEnvironment()` constructors and `Anthropic::webhook()` read it, so a client built from a
 * framework's config never reaches past that config.
 *
 * @internal
 */
class Environment
{
    public static function get(string $name): ?string
    {
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
