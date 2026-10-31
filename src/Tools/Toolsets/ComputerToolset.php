<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

/**
 * The computer toolset (`computer_toolset_20260801`): a driver overrides the members it can run on its machine
 * (`screenshot()`, `leftClick()`, `type()` ...), every coordinate in screenshot pixels, scaling its own job. `type`,
 * `key` and `hold_key` need `confirm` while they're served and on, as the official SDKs require.
 */
abstract class ComputerToolset extends Toolset
{
    public static function toolsetType(): string
    {
        return 'computer_toolset_20260801';
    }

    public static function family(): string
    {
        return 'computer';
    }

    protected static function members(): array
    {
        return [
            'screenshot' => ['screenshot', null, 'screenshot', true],
            'zoom' => ['zoom', null, 'screenshot', true],
            'left_click' => ['leftClick', 'Clicked.', 'none', true],
            'right_click' => ['rightClick', 'Right-clicked.', 'none', true],
            'middle_click' => ['middleClick', 'Middle-clicked.', 'none', true],
            'double_click' => ['doubleClick', 'Double-clicked.', 'none', true],
            'triple_click' => ['tripleClick', 'Triple-clicked.', 'none', true],
            'left_click_drag' => ['leftClickDrag', 'Dragged.', 'none', true],
            'mouse_move' => ['mouseMove', 'Moved the mouse.', 'none', true],
            'left_mouse_down' => ['leftMouseDown', 'Left mouse button pressed.', 'none', true],
            'left_mouse_up' => ['leftMouseUp', 'Left mouse button released.', 'none', true],
            'cursor_position' => ['cursorPosition', null, 'point', true],
            'scroll' => ['scroll', 'Scrolled {scroll_direction}.', 'none', true],
            'type' => ['type', 'Typed.', 'none', true],
            'key' => ['key', 'Pressed {text}.', 'none', true],
            'hold_key' => ['holdKey', 'Held {text} for {duration}s.', 'none', true],
            'wait' => ['wait', 'Waited {duration}s.', 'none', true],
        ];
    }

    protected static function defaults(): string
    {
        return self::class;
    }

    protected static function confirmed(): array
    {
        return ['type', 'key', 'hold_key'];
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    protected function screenshot(ToolsetCall $call, array $input): Screenshot
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `region`: `[x0, y0, x1, y1]`
     */
    protected function zoom(ToolsetCall $call, array $input): Screenshot
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `coordinate`: `[x, y]`, `text`: modifier keys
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
     * @param  array<array-key, mixed>  $input  `start_coordinate`, `coordinate`, `text`
     */
    protected function leftClickDrag(ToolsetCall $call, array $input): ?string
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `coordinate`
     */
    protected function mouseMove(ToolsetCall $call, array $input): ?string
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
    protected function cursorPosition(ToolsetCall $call, array $input): CursorPosition
    {
        $this->unavailable($call);
    }

    /**
     * @param  array<array-key, mixed>  $input  `scroll_direction`, `scroll_amount`, `coordinate`, `text`
     */
    protected function scroll(ToolsetCall $call, array $input): ?string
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
}
