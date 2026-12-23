<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Schema\ClassSchema;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Schema\Schema;
use Anthropic\Threads\ToolOutput;
use ArrayObject;
use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * A tool Claude can call, defined from an invokable class (`Tool::fromClass()`) or a closure (`Tool::make()`). Its
 * input schema comes from the parameters, as a structured output schema comes from a constructor's, and its
 * description from `#[Description]` or the docblock. `toArray()` is the definition for the request's `tools`, and
 * `result()` answers a `tool_use` block with its `tool_result`.
 */
class Tool implements ToolContract
{
    /**
     * The names the API takes.
     */
    public const NAME = '/^[a-zA-Z0-9_-]{1,128}$/D';

    /**
     * @param  array<array-key, mixed>  $inputSchema  the schema as written, every constraint in it
     * @param  array<string, mixed>  $options  the definition's other keys, as they are (`strict`, `cache_control`,
     *                                         `defer_loading`, `allowed_callers`, `eager_input_streaming`, `input_examples`)
     * @param  ReflectionFunctionAbstract|null  $function  the handler's parameters, or none when the handler takes the input
     *                                                     as an array (an `input_schema` of your own)
     * @param  ReflectionParameter|null  $callParameter  the handler's `ToolCall` parameter, when it has one
     */
    protected function __construct(
        public readonly string $name,
        public readonly ?string $description,
        public readonly array $inputSchema,
        public readonly array $options,
        private readonly Closure $handler,
        private readonly ?ReflectionFunctionAbstract $function,
        private readonly ?ReflectionParameter $callParameter = null,
    ) {}

    /**
     * A tool from a closure: its parameters are the input, `#[Description]` on it or its docblock the description.
     *
     * @param  array<string, mixed>  $options  any other key of the definition, as it is; an `input_schema` replaces
     *                                         the one from the parameters, and the closure then gets the input as an array
     */
    public static function make(string $name, Closure $handler, ?string $description = null, array $options = []): self
    {
        $function = new ReflectionFunction($handler);

        return self::build($name, $description ?? self::attribute($function) ?? self::docblock($function), fn (): Closure => $handler, $function, $options);
    }

    /**
     * A tool from an invokable class or object: `__invoke()`'s parameters are the input, a `#[Description]` on the
     * class or `__invoke()` (else the class's docblock, then `__invoke()`'s) the description, and its name in snake case
     * (`GetWeather`: `get_weather`) the name. A class name is built with no arguments; pass an object to build it
     * yourself, or the `instance` that runs the calls (a container's, a test double), while the definition stays the
     * class's.
     *
     * @param  class-string|object  $tool
     * @param  array<string, mixed>  $options  as `make()` takes them
     */
    public static function fromClass(string|object $tool, ?string $name = null, ?string $description = null, array $options = [], ?object $instance = null): self
    {
        if ($tool instanceof Closure) {
            throw new InvalidArgumentException('A closure becomes a tool through Tool::make($name, $closure).');
        }

        $class = new ReflectionClass($tool);

        if (! $class->hasMethod('__invoke')) {
            throw new InvalidArgumentException("[{$class->getName()}] needs an __invoke() method to be a tool.");
        }

        if ($name === null && $class->isAnonymous()) {
            throw new InvalidArgumentException('An anonymous class has no name to make the tool\'s of: pass it with name:.');
        }

        if ($instance === null && is_string($tool) && ! $class->isInstantiable()) {
            throw new InvalidArgumentException("[{$tool}] can't be built: pass the object that runs its calls with instance:.");
        }

        $method = $class->getMethod('__invoke');

        return self::build(
            $name ?? strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $class->getShortName())),
            $description ?? self::attribute($class) ?? self::attribute($method) ?? self::docblock($class) ?? self::docblock($method),
            function () use ($tool, $instance, $class, $method): Closure {
                $instance ??= is_string($tool) ? new $tool : $tool;

                if (! is_callable($instance)) {
                    throw new InvalidArgumentException('['.get_debug_type($instance)."] needs an __invoke() method to run the [{$class->getName()}] tool's calls.");
                }

                // the instance's own __invoke(), so a subclass or a double runs its override, with the class's parameter names
                $handler = $instance(...);
                self::sameParameters($method, new ReflectionFunction($handler), get_debug_type($instance));

                return $handler;
            },
            $method,
            $options,
        );
    }

    /**
     * The definition for the request's `tools`: a strict tool's schema sanitized, an `input_schema` of your own too, as
     * strict tool use takes it; `call()` still checks the input against the schema as written.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $schema = ($this->options['strict'] ?? false) === true ? Schema::sanitize($this->inputSchema) : $this->inputSchema;

        return [
            'name' => $this->name,
            ...($this->description === null ? [] : ['description' => $this->description]),
            // `{}` where the schema takes an object (a tool without parameters: `properties: {}`), not the `[]` an empty
            // array encodes as
            'input_schema' => EmptyObjects::schema($schema),
            ...$this->options,
        ];
    }

    /**
     * The definition for the `tools` of a Managed Agents agent: a custom tool, which takes only its name, its description, its
     * schema and who decides on a call (`$permission`: `always_allow`, the API's default, `always_ask` or `auto`). The options
     * the Messages API takes (`strict`, `cache_control`, ...) are left out, since an agent's tool refuses them.
     * `sessions()->events()->toolRunner()` answers its calls.
     *
     * @return array<string, mixed>
     */
    public function toAgentTool(?string $permission = null): array
    {
        $description = $this->agentDescription();

        if ($description === null || trim($description) === '') {
            throw new InvalidArgumentException("The [{$this->name}] tool needs a description to be an agent's: the API refuses a custom tool without one.");
        }

        if (self::hasReference($this->inputSchema)) {
            throw new InvalidArgumentException("The [{$this->name}] tool's schema has a \$ref, which the API refuses in an agent's tool: write out what it refers to in its place.");
        }

        return [
            'type' => 'custom',
            'name' => $this->name,
            'description' => $description,
            'input_schema' => EmptyObjects::schema($this->inputSchema),
            ...($permission === null ? [] : ['permission_policy' => ['type' => $permission]]),
        ];
    }

    /**
     * The description an agent's tool goes by, which it can't do without.
     */
    protected function agentDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Whether a schema refers to another, at any depth; a property called `$ref` has a schema there, not a text.
     *
     * @param  array<array-key, mixed>  $schema
     */
    private static function hasReference(array $schema): bool
    {
        foreach ($schema as $key => $value) {
            if (($key === '$ref' && is_string($value)) || (is_array($value) && self::hasReference($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs the tool on a call's input: checked against the schema as written (an input that fails throws a `ToolError`
     * listing what's wrong, so Claude can call again), then each parameter built as its type says. A handler that takes the
     * call itself (a `ToolCall`) runs through `result()` alone.
     *
     * @param  array<array-key, mixed>  $input
     *
     * @throws ToolError
     */
    public function call(array $input): mixed
    {
        return $this->run($input);
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    private function run(array $input, ?ToolCall $call = null): mixed
    {
        if ($this->callParameter !== null && $call === null) {
            throw new InvalidArgumentException("The [{$this->name}] tool's handler takes the call it answers (a ToolCall), which only result() has: give it the tool_use block.");
        }

        // the input of a block's toArray() holds its empty objects as `ArrayObject`s
        $input = EmptyObjects::plain($input);
        $errors = Schema::errors($input, $this->inputSchema);

        if ($errors !== []) {
            throw new ToolError("Invalid input:\n- ".implode("\n- ", $errors));
        }

        $input = Schema::hydrate($this->inputSchema, $input);

        $given = $this->callParameter === null ? [] : [$this->callParameter->getName() => $call];

        if ($this->function === null) {
            return $this->callParameter?->getPosition() === 0 ? ($this->handler)($call, $input) : ($this->handler)($input, ...$given);
        }

        return ($this->handler)(...[...ClassSchema::arguments($this->function, is_array($input) ? $input : []), ...$given]);
    }

    /**
     * The `tool_result` answering a `tool_use` block: what the tool returned as its content (a string or content blocks
     * as they are, `null` as none, anything else as its JSON), a `ToolRunning`'s with `status: running`, or a `ToolError`'s
     * with `is_error: true`. Any other exception isn't caught: its message can hold what Claude shouldn't see.
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     * @return array<string, mixed>
     */
    public function result(CreateResponseContent|array $toolUse): array
    {
        $block = $toolUse instanceof CreateResponseContent ? ['id' => $toolUse->id, 'name' => $toolUse->name, 'input' => $toolUse->input, 'toolset_name' => $toolUse->toolset_name] : $toolUse;

        if (! is_string($block['id'] ?? null)) {
            throw new InvalidArgumentException("A tool_use block needs its id for the [{$this->name}] result.");
        }

        $result = ['type' => 'tool_result', 'tool_use_id' => $block['id']];
        $toolset = is_string($block['toolset_name'] ?? null) ? ['toolset_name' => $block['toolset_name']] : [];
        $input = $block['input'] ?? [];
        $input = $input instanceof ArrayObject ? $input->getArrayCopy() : $input;

        try {
            if (! is_array($input)) {
                throw new ToolError("Invalid input:\n- \$: should be object, ".get_debug_type($input).' given');
            }

            // through call() where it can, which a subclass can override
            $value = $this->callParameter === null ? $this->call($input) : $this->run($input, new ToolCall($block['id'], is_string($block['name'] ?? null) ? $block['name'] : $this->name, EmptyObjects::plain($input), is_string($block['session_id'] ?? null) ? $block['session_id'] : null));

            if ($value instanceof ToolRunning) {
                return [...$result, 'content' => $value->content, 'status' => 'running', ...$toolset];
            }

            $content = ToolOutput::content($value);
        } catch (ToolError $e) {
            return [...$result, 'content' => $e->resultContent(), 'is_error' => true, ...$toolset];
        }

        return [...$result, ...($content === null ? [] : ['content' => $content]), ...$toolset];
    }

    /**
     * Whether a `tool_use` block calls this tool: its name, and no `toolset_name` (a toolset's member of the same name
     * is another tool).
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     */
    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? ['type' => $toolUse->type, 'name' => $toolUse->name, 'toolset_name' => $toolUse->toolset_name] : $toolUse;

        return ($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === $this->name && ($block['toolset_name'] ?? null) === null;
    }

    /**
     * @param  Closure(): Closure  $handler  what makes the handler, asked for once the definition's checks have passed
     * @param  array<string, mixed>  $options
     */
    private static function build(string $name, ?string $description, Closure $handler, ReflectionFunctionAbstract $function, array $options): self
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException("[{$name}] isn't a tool name the API takes: 1 to 128 letters, digits, underscores and hyphens.");
        }

        foreach (['name', 'description'] as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException("The tool's {$key} is an argument of its own, not an option: pass it with {$key}:.");
            }
        }

        $call = self::callParameter($function);

        if (array_key_exists('input_schema', $options)) {
            $schema = $options['input_schema'];
            unset($options['input_schema']);

            if (! is_array($schema) || ($schema['type'] ?? null) !== 'object') {
                throw new InvalidArgumentException("The [{$name}] tool's input_schema is an object schema (`type: object`), as the API takes it.");
            }

            return new self($name, $description, $schema, $options, $handler(), null, $call);
        }

        $schema = ['type' => 'object', ...ClassSchema::parameters($function, $name, except: $call?->getName()), 'additionalProperties' => false];

        return new self($name, $description, $schema, $options, $handler(), $function, $call);
    }

    /**
     * The parameter that takes the call itself, which Claude knows nothing of.
     */
    private static function callParameter(ReflectionFunctionAbstract $function): ?ReflectionParameter
    {
        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && $type->getName() === ToolCall::class) {
                return $parameter;
            }
        }

        return null;
    }

    /**
     * @param  ReflectionClass<object>|ReflectionFunctionAbstract  $reflection
     */
    private static function attribute(ReflectionClass|ReflectionFunctionAbstract $reflection): ?string
    {
        return ($reflection->getAttributes(Description::class)[0] ?? null)?->newInstance()->description;
    }

    /**
     * The docblock's text before its first tag, without inline tags (`{@see ...}`), each paragraph on one line and
     * each list item on its own.
     *
     * @param  ReflectionClass<object>|ReflectionFunctionAbstract  $reflection
     */
    private static function docblock(ReflectionClass|ReflectionFunctionAbstract $reflection): ?string
    {
        $lines = [];

        foreach (preg_split('/\R/', (string) $reflection->getDocComment()) ?: [] as $line) {
            $line = trim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?|\*/$#', '', $line));

            if (str_starts_with($line, '@')) {
                break;
            }

            $lines[] = $line;
        }

        // an inline tag keeps its text (`{@see Forecast}`: `Forecast`), even across lines
        $text = (string) preg_replace(['/\{@\w+\s*([^}]*)\}/', '/\h{2,}/', '/\h+$/m'], ['$1', ' ', ''], implode("\n", $lines));
        $text = trim((string) preg_replace(['/(?<=\S)\n(?=(?![-*]\s|\d+\.\s)\S)/', '/\n{3,}/'], [' ', "\n\n"], $text));

        return $text === '' ? null : $text;
    }

    /**
     * Throws when the instance running a class's calls can't take the arguments built from the class's parameters: a
     * parameter of the class's it doesn't have, or a required one of its own.
     */
    private static function sameParameters(ReflectionFunctionAbstract $class, ReflectionFunctionAbstract $instance, string $type): void
    {
        $nameOf = fn (ReflectionParameter $parameter): string => $parameter->getName();
        $names = array_map($nameOf, $class->getParameters());
        // a variadic parameter takes any name
        $missing = $instance->isVariadic() ? [] : array_diff($names, array_map($nameOf, $instance->getParameters()));
        $extra = array_diff(array_map($nameOf, array_filter($instance->getParameters(), fn (ReflectionParameter $parameter): bool => ! $parameter->isOptional())), $names);

        if ($missing !== [] || $extra !== []) {
            throw new InvalidArgumentException("[{$type}] runs the tool's calls with the class's parameter names, so its __invoke() takes \$".implode(', $', $names).'.');
        }
    }
}
