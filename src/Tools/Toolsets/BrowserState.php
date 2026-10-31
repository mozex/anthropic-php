<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * What the browser reports after a call: every tab (the whole set, never a change; one active when there are any), and
 * what changed since the last report. A change is the API's (`['type' => 'tab_opened', 'tab_id' => ...]`,
 * `download_started`, `download_completed`, `download_failed`), or one the toolset reads to Claude as a line of text
 * instead: `['type' => 'navigation_refused']`, `['type' => 'dialog_dismissed', 'kind' => 'confirm', 'message' => ...]`.
 */
class BrowserState
{
    /**
     * @param  list<Tab>  $tabs
     * @param  list<array<string, mixed>>  $stateChanges
     */
    public function __construct(
        public readonly array $tabs,
        public readonly array $stateChanges = [],
    ) {}
}
