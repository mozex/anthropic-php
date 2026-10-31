<?php

declare(strict_types=1);

namespace Anthropic\Exceptions;

use Exception;

/**
 * Thrown from a tool to answer its call with an error Claude reads: `Tool::result()` makes it a `tool_result` with
 * `is_error: true` and this content, a string or a list of content blocks (`text`, `image`, `document`,
 * `search_result`). Say what went wrong and what to try next ("Rate limit exceeded. Retry after 60 seconds."), as the
 * docs advise.
 */
class ToolError extends Exception
{
    /**
     * The content as given, one block put in a list; `Tool::result()` sends the message instead of content the API
     * would refuse.
     *
     * @var string|array<array-key, mixed>
     */
    public readonly string|array $content;

    /**
     * @param  string|array<array-key, mixed>  $content  a string, a list of blocks, or one block
     */
    public function __construct(string|array $content)
    {
        // one block, not in a list
        $this->content = is_array($content) && is_string($content['type'] ?? null) ? [$content] : $content;

        parent::__construct(is_string($this->content) ? $this->content : self::text($this->content));
    }

    /**
     * The blocks' text, with `[image]` and the like for the others, as the message.
     *
     * @param  array<array-key, mixed>  $content
     */
    private static function text(array $content): string
    {
        $parts = array_map(fn (mixed $block): string => match (true) {
            is_array($block) && is_string($block['text'] ?? null) => $block['text'],
            is_array($block) && is_string($block['type'] ?? null) => '['.$block['type'].']',
            default => '[unknown]',
        }, $content);

        return $parts === [] ? 'Tool error' : implode(' ', $parts);
    }
}
