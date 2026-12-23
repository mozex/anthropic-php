<?php

declare(strict_types=1);

namespace Anthropic\Responses\Messages;

/**
 * The block a paused response stopped inside (Resumable Messages), from its start: `incomplete_text`,
 * `incomplete_thinking`, `incomplete_connector_text`, `incomplete_tool_use`, `incomplete_server_tool_use`,
 * `incomplete_mcp_tool_use`, or a newer type. It's there to show; the API refuses it in `messages`, and never run a call
 * from one: its `partial_json` isn't whole.
 */
class CreateResponseIncompleteContent
{
    /**
     * @param  array<int|string, mixed>|null  $citations
     * @param  array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $text,
        public readonly ?string $thinking,
        public readonly ?array $citations,
        public readonly ?string $partial_json,
        public readonly ?string $tool_use_id,
        public readonly ?string $name,
        public readonly ?string $toolset_name,
        public readonly ?string $server_name,
        public readonly ?CreateResponseContentCaller $caller,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['text'] ?? null,
            $attributes['thinking'] ?? null,
            $attributes['citations'] ?? null,
            $attributes['partial_json'] ?? null,
            $attributes['tool_use_id'] ?? null,
            $attributes['name'] ?? null,
            $attributes['toolset_name'] ?? null,
            $attributes['server_name'] ?? null,
            isset($attributes['caller']) ? CreateResponseContentCaller::from($attributes['caller']) : null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
        ];

        if ($this->caller !== null) {
            $result['caller'] = $this->caller->toArray();
        }

        return array_replace($this->attributes, $result);
    }

    /**
     * The `incomplete_content` of a stream that stopped inside a block, as the API gives it without streaming: empty for
     * a type with no `incomplete_` form, such as `redacted_thinking`.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $block  the block as far as it came
     * @param  string  $json  a tool call's input as far as it came
     * @return list<array<array-key, mixed>>
     */
    public static function ofCut(array $block, string $json): array
    {
        $type = $block['type'] ?? null;

        return match ($type) {
            'text' => [['type' => 'incomplete_text', 'citations' => ($block['citations'] ?? null) ?: null] + $block],
            'thinking', 'connector_text' => [['type' => "incomplete_{$type}"] + array_diff_key($block, ['signature' => true])],
            'tool_use', 'server_tool_use', 'mcp_tool_use' => [[
                'type' => "incomplete_{$type}",
                'partial_json' => $json,
                'tool_use_id' => $block['id'] ?? null,
            ] + array_diff_key($block, ['id' => true, 'input' => true]) + ($type === 'tool_use' ? ['toolset_name' => null] : [])],
            default => [],
        };
    }
}
