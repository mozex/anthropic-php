<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Closure;
use Throwable;

/**
 * The browser toolset (`browser_toolset_20260801`): a driver overrides the members its browser can run (`navigate()`,
 * `screenshot()`, `leftClick()` ...) and `browserState()`, which reports the tabs after every call, refused and failed
 * ones too. Before a member runs: the URL policy for a `navigate` to a URL (throw a `ToolError` to refuse; none checks
 * nothing), the file policy for `file_upload` (none refuses every upload), then `confirm`. `javascript_exec`,
 * `file_upload`, `read_console` and `read_network` are off until `configs` turns them on, and the first two need
 * `confirm` then. A successful answer ends with a `browser_state` block; an error carries none, and its state changes
 * go out with the next answer.
 */
abstract class BrowserToolset extends Toolset
{
    /**
     * The members whose answer is one `browser_state` block, nothing beside it.
     */
    private const STATE_ONLY = ['new_tab', 'switch_tab', 'close_tab', 'list_tabs'];

    /**
     * What one `browser_state` block may list; the API refuses a longer one.
     */
    private const MAX_TABS = 100;

    private const MAX_CHANGES = 200;

    /**
     * The state changes an answer couldn't carry (an error's, another tab's opening), for the next one.
     *
     * @var list<array<string, mixed>>
     */
    private array $held = [];

    /**
     * The tabs of the last report.
     *
     * @var list<Tab>
     */
    private array $tabs = [];

    /**
     * @param  array<string, array<string, mixed>>  $configs  per member, `enabled` and `defer_loading`
     * @param  (Closure(ToolsetCall): bool)|null  $confirm  asked before every call; only `true` lets it run
     * @param  (Closure(ToolsetCall, string): mixed)|null  $urlPolicy  called with each `navigate` URL as Claude wrote it:
     *                                                                 it returns nothing to allow it, and throws a `ToolError` to refuse
     * @param  array<string, mixed>  $toolConfigs  the entry's other keys (`cache_control`)
     */
    public function __construct(
        array $configs = [],
        ?Closure $confirm = null,
        private readonly ?Closure $urlPolicy = null,
        private readonly ?FilePolicy $filePolicy = null,
        array $toolConfigs = [],
    ) {
        parent::__construct($configs, $confirm, $toolConfigs);
    }

    public static function toolsetType(): string
    {
        return 'browser_toolset_20260801';
    }

    public static function family(): string
    {
        return 'browser';
    }

    /**
     * What the browser is showing after a call: every tab, and what changed since the last report. Called after every
     * call; one that throws stops the run.
     */
    abstract protected function browserState(ToolsetCall $call): BrowserState;

    protected static function members(): array
    {
        return [
            'navigate' => ['navigate', null, 'navigate', true],
            'screenshot' => ['screenshot', null, 'screenshot', true],
            'zoom' => ['zoom', null, 'screenshot', true],
            'left_click' => ['leftClick', 'Clicked.', 'none', true],
            'right_click' => ['rightClick', 'Right-clicked.', 'none', true],
            'middle_click' => ['middleClick', 'Middle-clicked.', 'none', true],
            'double_click' => ['doubleClick', 'Double-clicked.', 'none', true],
            'triple_click' => ['tripleClick', 'Triple-clicked.', 'none', true],
            'hover' => ['hover', 'Hovered.', 'none', true],
            'left_click_drag' => ['leftClickDrag', 'Dragged.', 'none', true],
            'left_mouse_down' => ['leftMouseDown', 'Mouse button pressed.', 'none', true],
            'left_mouse_up' => ['leftMouseUp', 'Mouse button released.', 'none', true],
            'mouse_move' => ['mouseMove', 'Moved the mouse.', 'none', true],
            'scroll' => ['scroll', 'Scrolled {scroll_direction}.', 'none', true],
            'scroll_to' => ['scrollTo', 'Scrolled to {ref}.', 'none', true],
            'type' => ['type', 'Typed.', 'none', true],
            'key' => ['key', 'Pressed {text}.', 'none', true],
            'hold_key' => ['holdKey', 'Held {text} for {duration}s.', 'none', true],
            'wait' => ['wait', 'Waited {duration}s.', 'none', true],
            'read_page' => ['readPage', null, 'text', true],
            'find' => ['find', null, 'text', true],
            'get_page_text' => ['getPageText', null, 'text', true],
            'form_input' => ['formInput', 'Set the value of {ref}.', 'none', true],
            'file_upload' => ['fileUpload', 'Uploaded.', 'none', false],
            'read_console' => ['readConsole', null, 'text', false],
            'read_network' => ['readNetwork', null, 'text', false],
            'javascript_exec' => ['javascriptExec', null, 'text', false],
            'new_tab' => ['newTab', null, 'tab', true],
            'list_tabs' => ['listTabs', null, 'tabs', true],
            'switch_tab' => ['switchTab', null, 'tab', true],
            'close_tab' => ['closeTab', null, 'close', true],
        ];
    }

    protected static function defaults(): string
    {
        return self::class;
    }

    protected static function confirmed(): array
    {
        return ['javascript_exec', 'file_upload'];
    }

    protected function prepare(ToolsetCall $call): ToolsetCall
    {
        $named = $call->input['tab_id'] ?? null;

        // read as no tab, it would show confirm the active one while the driver may take `["tab-2"]` for tab-2
        if ($named !== null && ! is_scalar($named)) {
            throw new ToolError("invalid input for browser member '{$call->member}': tab_id: expected a string");
        }

        // the tab the call names, else the active one, so confirm and the URL policy judge where it will run
        $named = $named === null || (string) $named === '' ? null : (string) $named;
        $tab = null;

        foreach ($this->tabs as $candidate) {
            // the first, as the SDKs take it
            if ($named === null ? $candidate->active : $candidate->tabId === $named) {
                $tab = $candidate;

                break;
            }
        }

        $call = new ToolsetCall($call->member, $call->input, $call->toolUseId, $call->toolsetName, $tab === null ? null : self::url($tab->url), $named ?? $tab?->tabId);
        $input = $call->input;

        if ($call->member === 'navigate') {
            $input['url'] = $this->allowedUrl($call, $input['url'] ?? null);
        }

        if ($call->member === 'file_upload') {
            $input = $this->allowedUpload($input);
        }

        return new ToolsetCall($call->member, $input, $call->toolUseId, $call->toolsetName, $call->tabUrl, $call->tabId);
    }

    protected function finish(ToolsetCall $call, array $blocks, bool $error, mixed $result): array
    {
        try {
            $state = $this->browserState($call);
        } catch (Throwable $e) {
            throw new ToolsetException('browserState() failed, so the browser\'s tabs are unknown: '.$e->getMessage(), previous: $e);
        }

        $this->tabs = array_values(array_filter($state->tabs, fn (mixed $tab): bool => $tab instanceof Tab));
        $all = [...$this->held, ...$state->stateChanges];
        $this->held = [];

        // a tab member's answer is the block alone: its notices wait, as changes, for the next answer that can carry them
        if (! $error && in_array($call->member, self::STATE_ONLY, true)) {
            $notes = array_filter($all, fn (array $change): bool => in_array($change['type'] ?? null, ['navigation_refused', 'dialog_dismissed'], true));
            $this->held = array_values($notes);
            $all = array_values(array_diff_key($all, $notes));
        }

        [$changes, $notices] = $this->sorted($all);

        if (! $error && $call->member === 'new_tab') {
            [$refusal, $changes] = $this->opened($result, $changes);

            if ($refusal !== null) {
                $blocks = self::refusal($refusal);
                $error = true;
            }
        }

        if ($error) {
            // an error carries text only: the changes wait for the next answer
            $this->held = [...$this->held, ...$changes];

            return [[...$blocks, ...$notices], true];
        }

        $tabs = $this->listed();
        $block = ['type' => 'browser_state', 'tabs' => array_map(fn (Tab $tab): array => [
            'tab_id' => $tab->tabId,
            'title' => self::line($tab->title),
            'url' => self::url($tab->url),
            ...($tab->active ? ['active' => true] : []),
        ], $tabs)];

        // a tab opened past the ones listed is reported once it's among them
        $unlisted = array_filter($changes, fn (array $change): bool => ($change['type'] ?? null) === 'tab_opened'
            && in_array($change['tab_id'] ?? null, $this->tabIds($this->tabs), true) && ! in_array($change['tab_id'] ?? null, $this->tabIds($tabs), true));
        $changes = $this->shown(array_values(array_diff_key($changes, $unlisted)), $tabs);
        // the rest goes with the next answer, each change once
        $this->held = [...$this->held, ...array_values($unlisted), ...array_splice($changes, self::MAX_CHANGES)];

        return [[...$blocks, ...$notices, $changes === [] ? $block : [...$block, 'state_changes' => $changes]], false];
    }

    /**
     * @param  array<array-key, mixed>  $input  `url`, or `back`, `forward`, `reload`
     */
    protected function navigate(ToolsetCall $call, array $input): Navigation
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `tab_id`
     */
    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `region`, `tab_id`
     */
    protected function zoom(ToolsetCall $call, array $input): Screenshot
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `target` (a coordinate or a ref), `modifiers`, `tab_id`
     */
    protected function leftClick(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function rightClick(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function middleClick(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function doubleClick(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function tripleClick(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function hover(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function leftClickDrag(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function leftMouseDown(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function leftMouseUp(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function mouseMove(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `scroll_direction`, `scroll_amount`, `target`
     */
    protected function scroll(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `target` (a ref)
     */
    protected function scrollTo(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `text`
     */
    protected function type(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `text`, `repeat`
     */
    protected function key(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `text`, `duration`
     */
    protected function holdKey(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `duration`
     */
    protected function wait(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `filter`, `depth`
     */
    protected function readPage(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `query`
     */
    protected function find(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function getPageText(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `target` (a ref), `value`, `tab_id`
     */
    protected function formInput(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `paths` (resolved by the file policy) or `document_ids`, `target`, `tab_id`
     */
    protected function fileUpload(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function readConsole(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function readNetwork(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `text` (the script), `tab_id`
     */
    protected function javascriptExec(ToolsetCall $call, array $input): string
    {
        $this->unavailable($call);
    }

    /**
     * The tab opened, now the active one.
     *
     * @param  array<array-key, mixed>  $input
     */
    protected function newTab(ToolsetCall $call, array $input): Tab
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return list<Tab>
     */
    protected function listTabs(ToolsetCall $call, array $input): array
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `tab_id`
     */
    protected function switchTab(ToolsetCall $call, array $input): Tab
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `tab_id`
     */
    protected function closeTab(ToolsetCall $call, array $input): void
    {
        $this->unavailable($call);
    }

    /**
     * The URL a `navigate` goes to, once the URL policy allows it: `back`, `forward` and `reload` aren't URLs, and skip it.
     *
     * @throws ToolError
     */
    private function allowedUrl(ToolsetCall $call, mixed $url): string
    {
        if (! is_string($url)) {
            throw new ToolError("invalid input for browser member 'navigate': url: expected a string");
        }

        $keyword = strtolower(trim($url));

        if (in_array($keyword, ['back', 'forward', 'reload'], true)) {
            return $keyword;
        }

        if ($this->urlPolicy === null) {
            return $url;
        }

        try {
            $returned = ($this->urlPolicy)($call, $url);
        } catch (ToolError|ToolsetException $e) {
            throw $e;
        } catch (Throwable) {
            // its message isn't relayed: it can hold the URL
            throw new ToolError('refused by the URL policy');
        }

        // a predicate's `false` would otherwise pass: refusing is a ToolError's job
        if ($returned !== null) {
            throw new ToolsetException('The URL policy must return nothing (throw a ToolError to refuse).');
        }

        return $url;
    }

    /**
     * The upload's input, once the file policy allows it: its paths resolved, its documents allowlisted.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     *
     * @throws ToolError
     */
    private function allowedUpload(array $input): array
    {
        $paths = self::strings($input, 'paths');
        $documents = self::strings($input, 'document_ids');

        if ($this->filePolicy === null) {
            match (true) {
                $paths !== [] => throw new ToolError('file_upload has no configured upload roots'),
                $documents !== [] => throw new ToolError('file_upload has no configured document allowlist'),
                default => null,
            };

            return $input;
        }

        try {
            if ($paths !== []) {
                $input['paths'] = $this->filePolicy->uploadPaths($paths);
            }

            foreach ($documents as $document) {
                if (! $this->filePolicy->allowsDocument($document)) {
                    throw new ToolError('document not in the upload allowlist');
                }
            }
        } catch (ToolError|ToolsetException $e) {
            throw $e;
        } catch (Throwable) {
            throw new ToolError('the file policy could not vet the upload');
        }

        return $input;
    }

    /**
     * An input's list of strings, none when it's missing.
     *
     * @param  array<array-key, mixed>  $input
     * @return list<string>
     *
     * @throws ToolError
     */
    private static function strings(array $input, string $key): array
    {
        $list = $input[$key] ?? [];
        $strings = is_array($list) && array_is_list($list) ? array_values(array_filter($list, is_string(...))) : null;

        if ($strings === null || count($strings) !== count($list)) {
            throw new ToolError("invalid input for browser member 'file_upload': {$key}: expected a list of strings");
        }

        return $strings;
    }

    /**
     * The changes the block takes, and the lines the SDKs' own kinds read as (never in the block): a refused navigation,
     * up to three dismissed dialogs, then a count.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function sorted(array $changes): array
    {
        $kept = $notices = [];
        $refused = false;
        $dialogs = 0;

        foreach ($changes as $change) {
            $type = $change['type'] ?? null;

            if ($type === 'navigation_refused') {
                $refused = true;
            } elseif ($type === 'dialog_dismissed') {
                if (++$dialogs <= 3) {
                    $kind = is_string($change['kind'] ?? null) ? self::line($change['kind'], 20) : '';
                    $kind = $kind === '' ? 'dialog' : $kind;
                    $message = is_string($change['message'] ?? null) ? self::line($change['message'], 201) : '';
                    $message = self::cut($message, 200) === $message ? $message : self::cut($message, 199).'…';
                    $article = preg_match('/^[aeiou]/i', $kind) === 1 ? 'An' : 'A';
                    $named = $kind === 'dialog' ? 'dialog' : "{$kind} dialog";
                    $notices[] = ['type' => 'text', 'text' => "{$article} {$named}".($message === '' ? '' : ' '.json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).' was dismissed.'];
                }
            } else {
                $kept[] = $change;
            }
        }

        if ($refused) {
            array_unshift($notices, ['type' => 'text', 'text' => 'A navigation was refused.']);
        }

        if ($dialogs > 3) {
            $notices[] = ['type' => 'text', 'text' => ($dialogs - 3).' more dialogs were dismissed.'];
        }

        return [$kept, $notices];
    }

    /**
     * A `new_tab` answer's changes: the tab it returned must be the one active tab, and only its `tab_opened` goes with
     * this answer (another tab's waits for the next). A refusal's text when it isn't.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    private function opened(mixed $tab, array $changes): array
    {
        $active = array_values(array_filter($this->tabs, fn (Tab $candidate): bool => $candidate->active));

        if (! $tab instanceof Tab || count($active) !== 1 || $active[0]->tabId !== $tab->tabId) {
            return ['new_tab opened a tab, but the browser does not report it as the only active tab. Call list_tabs to see the tabs.', $changes];
        }

        $kept = [];

        foreach ($changes as $change) {
            if (($change['type'] ?? null) !== 'tab_opened') {
                $kept[] = $change;
            } elseif (($change['tab_id'] ?? null) !== $tab->tabId) {
                $this->held[] = $change;
            }
        }

        // first, so a long list of changes never leaves it for the next answer
        return [null, [['type' => 'tab_opened', 'tab_id' => $tab->tabId], ...$kept]];
    }

    /**
     * @param  list<Tab>  $tabs
     * @return list<string>
     */
    private function tabIds(array $tabs): array
    {
        return array_map(fn (Tab $tab): string => $tab->tabId, $tabs);
    }

    /**
     * The tabs one block may list: all of them, or the first ones and the active one, which a block needs.
     *
     * @return list<Tab>
     */
    private function listed(): array
    {
        $tabs = array_slice($this->tabs, 0, self::MAX_TABS);
        $active = array_filter(array_slice($this->tabs, self::MAX_TABS), fn (Tab $tab): bool => $tab->active);

        return $active === [] ? $tabs : [...array_slice($tabs, 0, self::MAX_TABS - count($active)), ...array_values($active)];
    }

    /**
     * The changes as sent: the first `tab_opened` of a tab still listed, the latest of each download, a download's
     * `path` only on a finished one the file policy shows, its URL and error on one line.
     *
     * @param  list<array<string, mixed>>  $changes
     * @param  list<Tab>  $tabs  the tabs the block lists
     * @return list<array<string, mixed>>
     */
    private function shown(array $changes, array $tabs): array
    {
        $listed = array_flip($this->tabIds($tabs));
        $shown = [];

        foreach ($changes as $change) {
            $type = is_string($change['type'] ?? null) ? $change['type'] : '';

            if ($type === 'tab_opened') {
                $tab = is_string($change['tab_id'] ?? null) ? $change['tab_id'] : '';

                if (isset($listed[$tab]) && ! isset($shown["tab:{$tab}"])) {
                    $shown["tab:{$tab}"] = ['type' => 'tab_opened', 'tab_id' => $tab];
                }

                continue;
            }

            if (str_starts_with($type, 'download_')) {
                $path = $change['path'] ?? null;
                unset($change['path']);

                if ($type === 'download_completed' && is_string($path) && self::line($path) === $path && $this->showsDownload($path)) {
                    $change['path'] = $path;
                }

                if (is_string($change['url'] ?? null)) {
                    $change['url'] = self::url($change['url']);
                }

                if (is_string($change['error'] ?? null)) {
                    $change['error'] = self::line($change['error']);
                }
            }

            $shown[is_string($change['download_id'] ?? null) ? 'download:'.$change['download_id'] : count($shown)] = $change;
        }

        return array_values($shown);
    }

    /**
     * Whether the file policy shows a download's path: one that fails to say hides it.
     */
    private function showsDownload(string $path): bool
    {
        try {
            return $this->filePolicy?->showsDownload($path) ?? false;
        } catch (Throwable) {
            return false;
        }
    }
}
