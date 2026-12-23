<?php

declare(strict_types=1);

namespace Anthropic\Tools;

/**
 * The call a tool is answering, for a handler that has a parameter of this type: its ID, which a job started now gives
 * its result by later, its name and its input as Claude wrote it, and the Managed Agents session that made it, null for a
 * Messages call. The parameter isn't part of the tool's schema.
 */
class ToolCall
{
    /**
     * @param  array<array-key, mixed>  $input
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $input,
        public readonly ?string $sessionId = null,
    ) {}
}
