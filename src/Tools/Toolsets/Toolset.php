<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Schema\EmptyObjects;
use ArrayObject;
use Closure;
use ReflectionMethod;
use Throwable;

/**
 * A client toolset's handler (a browser's, a computer's), a port of the official SDKs' abstract toolsets: one `tools`
 * entry with no name, its calls told apart by their `toolset_name`, each member a protected method a driver overrides.
 * A member the driver doesn't override is sent as disabled, so Claude never calls it; overriding `execute()` serves them
 * all. Before a member runs, `confirm` (when given) is asked, and must answer `true`. Every outcome is a `tool_result`
 * with `toolset_name`: a refusal (a `ToolError`) or a failure with `is_error` and text only, Claude's to read; a setup
 * or contract mistake throws a `ToolsetException`, which stops the run.
 */
abstract class Toolset implements ToolContract
{
    private const FIELD_MAX = 4096;

    /**
     * The `configs` as sent: the given ones, with each member the driver doesn't serve turned off.
     *
     * @var array<string, array<string, mixed>>
     */
    private readonly array $wireConfigs;

    /**
     * The members Claude may call: on, and served.
     *
     * @var array<string, true>
     */
    private readonly array $enabled;

    /**
     * The members `configs` names, so one turned off answers "not permitted", not "not available".
     *
     * @var array<string, true>
     */
    private readonly array $configured;

    /**
     * @param  array<string, array<string, mixed>>  $configs  per member, `enabled` and `defer_loading`, as the API takes them
     * @param  (Closure(ToolsetCall): bool)|null  $confirm  asked before every call; only `true` lets it run
     * @param  array<string, mixed>  $toolConfigs  the entry's other keys (`cache_control`)
     */
    public function __construct(
        array $configs = [],
        private readonly ?Closure $confirm = null,
        private readonly array $toolConfigs = [],
    ) {
        foreach (['type', 'name', 'configs'] as $key) {
            if (array_key_exists($key, $toolConfigs)) {
                throw new ToolsetException("toolConfigs can't set `{$key}`: the toolset sets it.");
            }
        }

        $members = static::members();

        foreach ($configs as $member => $config) {
            if (! isset($members[$member])) {
                throw new ToolsetException("configs names '{$member}', which isn't a ".static::family().' toolset member.');
            }

            if (! is_array($config)) {
                throw new ToolsetException("configs['{$member}'] must be an array of `enabled` and `defer_loading`.");
            }
        }

        $wire = [];
        $enabled = [];

        foreach ($members as $member => [$method, , , $default]) {
            $config = $configs[$member] ?? [];
            // only a real true turns a member on: a string's `false` (from the environment, say) leaves it off
            $on = array_key_exists('enabled', $config) ? $config['enabled'] === true : $default;
            $served = $this->serves($method);

            if (! $served && ($config['enabled'] ?? null) === true) {
                throw new ToolsetException("configs enable '{$member}', which this toolset doesn't implement.");
            }

            if ($on && $served) {
                $enabled[$member] = true;
            }

            // what the toolset decided, a boolean, so the API never reads another value its own way; not served is off
            if (array_key_exists('enabled', $config) || ($on && ! $served)) {
                $config['enabled'] = $on && $served;
            }

            if ($config !== []) {
                $wire[$member] = $config;
            }
        }

        if ($enabled === []) {
            throw new ToolsetException('This '.static::family().' toolset enables no member it implements, which the API refuses.');
        }

        $unconfirmed = array_filter(static::confirmed(), fn (string $member): bool => isset($enabled[$member]));
        sort($unconfirmed);

        if ($unconfirmed !== [] && $confirm === null) {
            throw new ToolsetException(json_encode($unconfirmed).' requires a confirm callable: pass confirm: <callable>, or disable it in configs');
        }

        $this->wireConfigs = $wire;
        $this->enabled = $enabled;
        $this->configured = array_fill_keys(array_keys($configs), true);
    }

    /**
     * The `tools` entry's type, as `browser_toolset_20260801`.
     */
    abstract public static function toolsetType(): string;

    /**
     * The `toolset_name` its calls carry, as `browser`.
     */
    abstract public static function family(): string;

    /**
     * Each member, by its wire name: its method, the line a pure action answers with (`{key}` filled from the input),
     * the kind of answer it gives, and whether the API has it on by default.
     *
     * @return array<string, array{0: string, 1: ?string, 2: 'none'|'text'|'screenshot'|'navigate'|'tab'|'tabs'|'close'|'point', 3: bool}>
     */
    abstract protected static function members(): array;

    /**
     * The class whose member methods are the defaults: one a driver doesn't override isn't served.
     */
    abstract protected static function defaults(): string;

    /**
     * The members that need `confirm` while they're on.
     *
     * @return list<string>
     */
    protected static function confirmed(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [...$this->toolConfigs, 'type' => static::toolsetType(), ...($this->wireConfigs === [] ? [] : ['configs' => $this->wireConfigs])];
    }

    /**
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     */
    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? ['type' => $toolUse->type, 'toolset_name' => $toolUse->toolset_name] : $toolUse;

        return ($block['type'] ?? null) === 'tool_use' && ($block['toolset_name'] ?? null) === static::family();
    }

    /**
     * Runs the call and answers it: the member's blocks, or the refusal's or failure's text with `is_error`. A
     * `ToolsetException` propagates.
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     * @return array<string, mixed>
     */
    public function result(CreateResponseContent|array $toolUse): array
    {
        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;

        if (($block['toolset_name'] ?? null) !== static::family()) {
            throw new ToolsetException('This '.static::family().' toolset was handed a call of another: its answer would carry the wrong toolset_name.');
        }

        $input = $block['input'] ?? [];
        $call = new ToolsetCall(
            is_string($block['name'] ?? null) ? $block['name'] : '',
            EmptyObjects::plain($input instanceof ArrayObject ? $input->getArrayCopy() : (is_array($input) ? $input : [])),
            is_string($block['id'] ?? null) ? $block['id'] : '',
            static::family(),
        );

        [$content, $error] = $this->answer($call);

        return ['type' => 'tool_result', 'tool_use_id' => $call->toolUseId, 'toolset_name' => static::family(), 'content' => $content, ...($error ? ['is_error' => true] : [])];
    }

    /**
     * Runs a member: its method, through the fixed table, never a name Claude sent. Override it to serve every member
     * at once; the checks have run before it.
     */
    protected function execute(ToolsetCall $call): mixed
    {
        $method = static::members()[$call->member][0];

        return $this->{$method}($call, $call->input);
    }

    /**
     * The call as the member gets it, once its input is checked (a policy's work): a `ToolError` refuses it.
     *
     * @throws ToolError
     */
    protected function prepare(ToolsetCall $call): ToolsetCall
    {
        return $call;
    }

    /**
     * The answer's content and whether it's an error, once the call is answered or refused: called once a call, with
     * the member's result on a success. It never throws a refusal: it turns one into its answer.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    protected function finish(ToolsetCall $call, array $blocks, bool $error, mixed $result): array
    {
        return [$blocks, $error];
    }

    /**
     * Refuses a member the driver doesn't run here: the body of every member's default.
     *
     * @throws ToolError
     */
    protected function unavailable(ToolsetCall $call): never
    {
        throw new ToolError('The '.static::family()." toolset member '{$call->member}' is not available in this environment.");
    }

    /**
     * One line of text for Claude: control characters, line and bidirectional marks folded to a space, cut to 4,096
     * characters.
     */
    protected static function line(string $text, int $max = self::FIELD_MAX): string
    {
        $text = (string) preg_replace('/[\p{Cc}\x{061C}\x{2028}\x{2029}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', self::utf8($text));

        return self::cut(trim($text), $max);
    }

    /**
     * A URL on one line, one too long cut to its first 4,095 characters after an ellipsis, as the SDKs cut it: Claude
     * reads it as cut, never as whole.
     */
    protected static function url(string $url): string
    {
        $line = self::line($url, 4097);

        return self::cut($line, 4096) === $line ? $line : '…'.self::cut($line, 4095);
    }

    /**
     * Text cut to so many characters, never inside one.
     */
    protected static function cut(string $text, int $max = self::FIELD_MAX): string
    {
        return preg_match('/^.{0,'.$max.'}/us', $text, $match) === 1 ? $match[0] : $text;
    }

    /**
     * A name for Claude to read in a refusal: one line, its quotes and runs of spaces folded, at most 200 characters.
     */
    protected static function quoted(string $name): string
    {
        return trim((string) preg_replace("/['\s]+/u", ' ', self::line($name, 200)));
    }

    /**
     * A refusal's text with its error blocks, for a subclass's finish().
     *
     * @return list<array<string, mixed>>
     */
    protected static function refusal(string $text): array
    {
        return self::errorBlocks($text);
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function answer(ToolsetCall $call): array
    {
        $result = null;

        try {
            $this->resolve($call);
            $call = $this->prepare($call);
            $this->confirm($call);
            $result = $this->execute($call);
            $blocks = $this->rendered($call, $result);
            $error = false;
        } catch (ToolsetException $e) {
            throw $e;
        } catch (ToolError $e) {
            $blocks = self::errorBlocks($e->resultContent());
            $error = true;
        } catch (Throwable $e) {
            $blocks = self::errorBlocks(ToolError::messageOf($e));
            $error = true;
        }

        // outside the try: a report drained here must never be drained twice
        return $this->finish($call, $blocks, $error, $error ? null : $result);
    }

    /**
     * @throws ToolError
     */
    private function resolve(ToolsetCall $call): void
    {
        $members = static::members();

        if (! isset($members[$call->member])) {
            // folded: the name is Claude's
            throw new ToolError('Error: unknown '.static::family()." toolset member '".self::quoted($call->member)."'");
        }

        if (! isset($this->enabled[$call->member])) {
            // one `configs` names is the application's choice, served or not
            $served = $this->serves($members[$call->member][0]) || isset($this->configured[$call->member]);

            throw new ToolError($served
                ? "The '{$call->member}' action is not permitted by this application's permissions and cannot be used in this session."
                : 'The '.static::family()." toolset member '{$call->member}' is not available in this environment.");
        }
    }

    /**
     * @throws ToolError
     */
    private function confirm(ToolsetCall $call): void
    {
        if ($this->confirm === null) {
            return;
        }

        try {
            $granted = ($this->confirm)($call);
        } catch (ToolError|ToolsetException $e) {
            throw $e;
        } catch (Throwable) {
            throw new ToolError("Permission to run '{$call->member}' could not be obtained (the confirmation prompt failed). Do not retry it unless the user asks you to.");
        }

        if ($granted !== true) {
            throw new ToolError("The user did not grant permission to run '{$call->member}'. Do not retry it unless the user asks you to.");
        }
    }

    /**
     * A member's answer as content blocks, by its kind.
     *
     * @return list<array<string, mixed>>
     */
    private function rendered(ToolsetCall $call, mixed $result): array
    {
        [, $template, $kind] = static::members()[$call->member];

        return match ($kind) {
            'none' => $this->action($call, (string) $template, $result),
            'text' => is_string($result)
                ? [['type' => 'text', 'text' => $result === '' ? '(empty)' : self::utf8($result)]]
                : throw $this->wrongResult($call, 'a string'),
            'screenshot' => $result instanceof Screenshot
                ? [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $result->mediaType, 'data' => $result->data]]]
                : throw $this->wrongResult($call, 'a Screenshot'),
            'navigate' => $result instanceof Navigation
                ? [['type' => 'text', 'text' => 'Navigated to '.self::url($result->url).($result->title === null ? '' : ' — '.self::line($result->title)).($result->status === null ? '' : " (HTTP {$result->status})")]]
                : throw $this->wrongResult($call, 'a Navigation'),
            'point' => $result instanceof CursorPosition
                ? [['type' => 'text', 'text' => "X={$result->x}, Y={$result->y}"]]
                : throw $this->wrongResult($call, 'a CursorPosition'),
            // a tab member's answer is the browser_state block alone
            'tab' => $result instanceof Tab ? [] : throw $this->wrongResult($call, 'a Tab'),
            'tabs' => is_array($result) && array_filter($result, fn (mixed $tab): bool => ! $tab instanceof Tab) === [] ? [] : throw $this->wrongResult($call, 'a list of Tabs'),
            'close' => [],
        };
    }

    /**
     * A pure action's line, its keys filled from the input in one pass (a value holding `{ref}` stays as it is), and
     * the line the driver returned after it.
     *
     * @return list<array<string, mixed>>
     */
    private function action(ToolsetCall $call, string $template, mixed $result): array
    {
        if ($result !== null && ! is_string($result)) {
            throw $this->wrongResult($call, 'a string or nothing');
        }

        $target = is_array($call->input['target'] ?? null) ? $call->input['target'] : [];
        $values = [];

        foreach (['scroll_direction' => $call->input['scroll_direction'] ?? null, 'text' => $call->input['text'] ?? null, 'duration' => $call->input['duration'] ?? null, 'ref' => $target['ref'] ?? $call->input['ref'] ?? null] as $key => $value) {
            $values['{'.$key.'}'] = is_scalar($value) ? self::line((string) $value) : '';
        }

        $line = is_string($result) ? self::line($result) : '';

        return [['type' => 'text', 'text' => strtr($template, $values)], ...($line === '' ? [] : [['type' => 'text', 'text' => $line]])];
    }

    /**
     * An error's text blocks: text only (the API takes no image there), each cut, none empty.
     *
     * @param  string|array<array-key, mixed>  $content
     * @return list<array<string, mixed>>
     */
    private static function errorBlocks(string|array $content): array
    {
        $texts = is_string($content) ? [$content] : array_map(fn (mixed $block): string => is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null) ? $block['text'] : '', $content);
        $blocks = [];

        foreach ($texts as $text) {
            $text = self::cut(self::utf8($text));

            if ($text !== '') {
                $blocks[] = ['type' => 'text', 'text' => $text];
            }
        }

        return $blocks === [] ? [['type' => 'text', 'text' => 'The tool call failed with an empty error message.']] : $blocks;
    }

    private function serves(string $method): bool
    {
        // an execute() of the driver's own serves every member
        return (new ReflectionMethod($this, 'execute'))->getDeclaringClass()->getName() !== self::class
            || (new ReflectionMethod($this, $method))->getDeclaringClass()->getName() !== static::defaults();
    }

    private function wrongResult(ToolsetCall $call, string $expected): ToolsetException
    {
        return new ToolsetException("The '{$call->member}' member must return {$expected}.");
    }

    /**
     * Text as valid UTF-8: the next request is JSON.
     */
    private static function utf8(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }
}
