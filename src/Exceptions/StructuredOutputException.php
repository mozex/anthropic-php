<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use Exception;

/**
 * A reply `parse()` can't turn into what was asked for: Claude refused (`refusal`), ran out of tokens (`max_tokens`),
 * sent no JSON (`no_json`), or JSON the schema rejects (`invalid`, with each error in `$errors`).
 */
class StructuredOutputException extends Exception
{
    /**
     * @param  'refusal'|'max_tokens'|'no_json'|'invalid'  $reason
     * @param  list<string>  $errors
     */
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly array $errors = [],
        public readonly ?string $text = null,
    ) {
        parent::__construct($message);
    }

    public static function refused(): self
    {
        return new self('Claude refused, so the reply holds no structured output: its stop_details say why.', 'refusal');
    }

    public static function truncated(): self
    {
        return new self('The reply hit max_tokens before its JSON was whole: send the request again with more.', 'max_tokens');
    }

    public static function noJson(?string $text): self
    {
        return new self('The reply holds no JSON to parse.', 'no_json', [], $text);
    }

    /**
     * @param  list<string>  $errors
     */
    public static function invalid(array $errors, string $text): self
    {
        return new self('The reply doesn\'t match the schema: '.implode('; ', $errors), 'invalid', $errors, $text);
    }
}
