<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * One call of a toolset member, as its method, `confirm` and the URL policy get it: the member, its input as Claude
 * sent it (a copy, so a change stays the call's own), the `tool_use` block's id, and for a browser the tab the call
 * names in its `tab_id`, else the active one, as the last report had it (its URL on one line; null when the named tab
 * wasn't in that report).
 */
class ToolsetCall
{
    /**
     * @param  array<array-key, mixed>  $input
     */
    public function __construct(
        public readonly string $member,
        public readonly array $input,
        public readonly string $toolUseId,
        public readonly string $toolsetName,
        public readonly ?string $tabUrl = null,
        public readonly ?string $tabId = null,
    ) {}
}
