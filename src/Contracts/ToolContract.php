<?php

declare(strict_types=1);

namespace Anthropic\Contracts;

use Anthropic\Responses\Messages\CreateResponseContent;

/**
 * A tool the tool runner can answer calls of: a `Tools\Tool`, or a toolset's handler.
 */
interface ToolContract
{
    /**
     * The entry for the request's `tools`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * Whether this tool answers a `tool_use` block.
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     */
    public function handles(CreateResponseContent|array $toolUse): bool;

    /**
     * The `tool_result` answering a `tool_use` block this tool handles.
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     * @return array<string, mixed>
     */
    public function result(CreateResponseContent|array $toolUse): array;
}
