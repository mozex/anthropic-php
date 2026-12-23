<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use Exception;

/**
 * A reply `parse()` can't turn into what was asked for: Claude refused (`refusal`), ran out of tokens or of context window
 * (`max_tokens`) or of the time one request has (`server_timeout`, with Resumable Messages), never matched the schema
 * (`schema_enforcement_failed`, from models later than Claude 5.5: the same request can succeed), hasn't finished its turn
 * (`pause_turn`), sent no JSON (`no_json`), or JSON the schema rejects (`invalid`, with each error in `$errors`).
 */
class StructuredOutputException extends Exception
{
    /**
     * @param  'refusal'|'max_tokens'|'server_timeout'|'schema_enforcement_failed'|'pause_turn'|'no_json'|'invalid'  $reason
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

    public static function windowExceeded(): self
    {
        return new self('The reply filled the context window before its JSON was whole: send a shorter conversation.', 'max_tokens');
    }

    public static function timedOut(): self
    {
        return new self('The request reached the server timeout before its JSON was whole: send it again, or ask for less at once.', 'server_timeout');
    }

    public static function schemaEnforcementFailed(): self
    {
        return new self('Claude\'s output never matched the schema, so the API ended the reply: send the same request again, and check that the prompt and the schema ask for the same thing if it keeps failing.', 'schema_enforcement_failed');
    }

    public static function paused(): self
    {
        return new self('The turn is paused, not finished: send the reply back as the last assistant message to let Claude go on.', 'pause_turn');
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
