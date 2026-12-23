<?php

declare(strict_types=1);

namespace Anthropic\Threads;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Stringable;

/**
 * What a tool gave as the content of a `tool_result`, and the later results of a call that ran on.
 *
 * @internal for the tools, the tool runner, a message thread and the Laravel package
 */
class ToolOutput
{
    /**
     * A tool's output as a result's content: a string or content blocks as they are, null as none, anything else as its JSON.
     *
     * @return string|list<mixed>|null
     */
    public static function content(mixed $value): string|array|null
    {
        return match (true) {
            $value === null, is_string($value) => $value,
            $value instanceof Stringable => (string) $value,
            self::isBlocks($value) => $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        };
    }

    /**
     * A later result of a running call, as the API takes it: a `ToolError` ends the call as failed, whose content is text and
     * never empty; an empty final one says that the call has finished, since Claude can wait for more otherwise; text that
     * isn't UTF-8 is mended, since it would fail every turn from then on. Null when an update says nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function later(string $toolUseId, mixed $output, bool $ends): ?array
    {
        $failed = $output instanceof ToolError;
        $content = self::content($failed ? $output->resultContent() : $output);
        // the API takes no empty text block either
        $content = is_array($content)
            ? array_values(array_filter(array_map(self::mended(...), $content), fn (mixed $block): bool => ! is_array($block) || ($block['type'] ?? null) !== 'text' || ! in_array($block['text'] ?? '', ['', null], true)))
            : self::utf8($content ?? '');

        if (is_array($content) && in_array('tool_reference', array_column(array_filter($content, is_array(...)), 'type'), true)) {
            throw new InvalidArgumentException('A call that ran on takes no tool_reference blocks: the API takes them in a call\'s only result.');
        }

        if ($content === [] || (is_string($content) && trim($content) === '')) {
            if (! $ends) {
                return null;
            }

            $content = $failed ? 'The call failed.' : 'The call has finished.';
        }

        return self::block($toolUseId, $content, match (true) {
            ! $ends => 'running',
            $failed => 'failed',
            default => null,
        });
    }

    /**
     * What ends a call whose outcome was refused, so that Claude neither waits for it nor makes the call again.
     *
     * @return array<string, mixed>
     */
    public static function withheld(string $toolUseId, string $name): array
    {
        return self::block($toolUseId, ($name === '' ? '' : "{$name}: ").'This tool call has finished. Its output was withheld.', null);
    }

    /**
     * Two results of a call that go in one message, as one: the output of both, and the newer one's status.
     *
     * @param  array<string, mixed>  $older
     * @param  array<string, mixed>  $newer
     * @return array<string, mixed>
     */
    public static function joined(array $older, array $newer): array
    {
        [$first, $second] = [$older['content'] ?? '', $newer['content'] ?? ''];
        $content = is_string($first) && is_string($second)
            ? implode("\n", array_filter([$first, $second], fn (string $text): bool => $text !== ''))
            : [...self::blocks($first), ...self::blocks($second)];

        return self::block(is_string($newer['tool_use_id'] ?? null) ? $newer['tool_use_id'] : '', $content, is_string($newer['status'] ?? null) ? $newer['status'] : (($newer['is_error'] ?? false) === true ? 'failed' : null));
    }

    /**
     * Whether a result's output ends with another's, or is it, as one joined to it does.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $other
     */
    public static function endsWith(array $result, array $other): bool
    {
        [$whole, $end] = [$result['content'] ?? '', $other['content'] ?? ''];

        if (is_string($whole) && is_string($end)) {
            return $whole === $end || str_ends_with($whole, "\n".$end);
        }

        $end = self::blocks($end);

        return $end !== [] && array_slice(self::blocks($whole), -count($end)) == $end;
    }

    /**
     * @param  string|list<mixed>  $content
     * @return array<string, mixed>
     */
    private static function block(string $toolUseId, string|array $content, ?string $status): array
    {
        if ($status === 'failed' && is_array($content)) {
            // the API takes text alone in a failed result
            $content = array_map(fn (mixed $block): mixed => ! is_array($block) || ($block['type'] ?? null) === 'text' ? $block : ['type' => 'text', 'text' => '['.(is_string($block['type'] ?? null) ? $block['type'] : 'unknown').']'], $content);
        }

        return ['type' => 'tool_result', 'tool_use_id' => $toolUseId, 'content' => $content, ...($status === null || $status === 'completed' ? [] : ['status' => $status])];
    }

    /**
     * @return list<mixed>
     */
    private static function blocks(mixed $content): array
    {
        return match (true) {
            is_array($content) => array_values($content),
            is_string($content) && $content !== '' => [['type' => 'text', 'text' => $content]],
            default => [],
        };
    }

    /**
     * Whether a value is a list of content blocks, each with its `type`.
     *
     * @phpstan-assert-if-true list<mixed> $value
     */
    private static function isBlocks(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, fn (mixed $block): bool => ! is_array($block) || ! is_string($block['type'] ?? null)) === [];
    }

    /**
     * A text, or a text block, with bytes that aren't UTF-8 as U+FFFD.
     */
    private static function mended(mixed $value): mixed
    {
        return is_array($value) && is_string($value['text'] ?? null) ? [...$value, 'text' => self::utf8($value['text'])] : $value;
    }

    private static function utf8(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }
}
