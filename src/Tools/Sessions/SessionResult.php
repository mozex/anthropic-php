<?php

declare(strict_types=1);

namespace Anthropic\Tools\Sessions;

use Anthropic\Exceptions\ToolError;
use Anthropic\Threads\ToolOutput;
use Throwable;

/**
 * A tool's result as the event that answers a session's call. A session takes fewer kinds of block than a message does, and
 * a call that got none keeps the session waiting, so everything is made something it takes.
 *
 * @internal
 */
class SessionResult
{
    private const EMPTY = '(no output)';

    /**
     * The event for a `tool_result` block, as `Tool::result()` makes it.
     *
     * @param  array<array-key, mixed>  $result
     * @return array<string, mixed>
     */
    public static function from(string $callId, array $result): array
    {
        $failed = ($result['is_error'] ?? false) === true;
        $content = $result['content'] ?? null;
        $blocks = array_map(fn (mixed $block): array => self::block($block, $failed), is_array($content) ? array_values($content) : [['type' => 'text', 'text' => is_string($content) ? $content : '']]);

        $event = [
            'type' => 'user.custom_tool_result',
            'custom_tool_use_id' => $callId,
            'content' => $blocks === [] ? [self::text(self::EMPTY)] : $blocks,
            'is_error' => $failed,
        ];

        // one that can't be sent at all would fail at every try, and the session waits for as long
        return json_encode($event['content']) === false ? self::error($callId, 'The tool\'s result can\'t be sent: '.json_last_error_msg()) : $event;
    }

    /**
     * The event for what a call that ran on gave in the end: a `ToolError`, or any other exception, is a failure.
     *
     * @return array<string, mixed>
     */
    public static function late(string $callId, mixed $output): array
    {
        return self::from($callId, match (true) {
            $output instanceof ToolError => ['content' => $output->resultContent(), 'is_error' => true],
            $output instanceof Throwable => ['content' => ToolError::messageOf($output), 'is_error' => true],
            default => ['content' => ToolOutput::content($output)],
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(string $callId, string $message): array
    {
        return self::from($callId, ['content' => $message, 'is_error' => true]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function block(mixed $block, bool $failed): array
    {
        if (! is_array($block)) {
            return self::text(self::json($block));
        }

        $type = $block['type'] ?? null;

        if ($type === 'text') {
            // a session's text has no citations, no cache_control
            return self::text(is_string($block['text'] ?? null) ? $block['text'] : '');
        }

        if ($failed) {
            // text alone in a failed result
            return self::text('['.(is_string($type) ? $type : 'unknown').']');
        }

        return match ($type) {
            'image' => self::mended(array_intersect_key($block, ['type' => true, 'source' => true])),
            'document' => self::mended(array_intersect_key($block, ['type' => true, 'source' => true, 'title' => true, 'context' => true])),
            'search_result' => self::mended([
                'type' => 'search_result',
                'source' => $block['source'] ?? '',
                'title' => $block['title'] ?? '',
                'content' => array_map(fn (mixed $part): array => self::text(is_array($part) && is_string($part['text'] ?? null) ? $part['text'] : ''), is_array($block['content'] ?? null) ? array_values($block['content']) : []),
                // required here, where a message can leave it out
                'citations' => ['enabled' => is_array($block['citations'] ?? null) && ($block['citations']['enabled'] ?? false) === true],
            ]),
            default => self::text(self::json($block)),
        };
    }

    /**
     * @return array{type: string, text: string}
     */
    private static function text(string $text): array
    {
        // the API takes no empty text
        return ['type' => 'text', 'text' => $text === '' ? self::EMPTY : ToolOutput::utf8($text)];
    }

    /**
     * A block whose every text is UTF-8, as JSON holds nothing else.
     *
     * @param  array<array-key, mixed>  $block
     * @return array<array-key, mixed>
     */
    private static function mended(array $block): array
    {
        array_walk_recursive($block, function (mixed &$value): void {
            $value = is_string($value) ? ToolOutput::utf8($value) : $value;
        });

        return $block;
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
