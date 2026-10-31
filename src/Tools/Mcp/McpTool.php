<?php

declare(strict_types=1);

namespace Anthropic\Tools\Mcp;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\UnsupportedMcpValueException;
use Anthropic\Tools\Tool;
use ArrayObject;
use Closure;

/**
 * A tool on an MCP server, for the tool runner (`Mcp::tool()` builds it). Its definition is the server's, and each call
 * goes to the server as Claude made it, unchecked here, since the server checks its own input. The server's result
 * becomes the `tool_result`: its content as blocks, an error with `is_error`.
 */
class McpTool extends Tool
{
    /**
     * The keywords whose value is a map of schemas.
     */
    private const SCHEMA_MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies'];

    /**
     * The keywords whose value is a schema.
     */
    private const SCHEMAS = ['additionalProperties', 'items', 'additionalItems', 'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema'];

    /**
     * The keywords whose value is a list of schemas.
     */
    private const SCHEMA_LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * @param  array<array-key, mixed>  $inputSchema
     * @param  array<string, mixed>  $options
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $send
     */
    protected function __construct(string $name, ?string $description, array $inputSchema, array $options, private readonly Closure $send)
    {
        parent::__construct($name, $description, $inputSchema, $options, $send, null);
    }

    /**
     * @param  array<array-key, mixed>  $definition  an MCP tool definition (`name`, `description`, `inputSchema`)
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $send
     * @param  array<string, mixed>  $options
     */
    public static function fromDefinition(array $definition, Closure $send, array $options = []): self
    {
        $name = $definition['name'] ?? null;
        $schema = $definition['inputSchema'] ?? null;
        $description = $definition['description'] ?? null;

        if (! is_string($name) || preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('['.(is_string($name) ? $name : get_debug_type($name))."] isn't a tool name the API takes: 1 to 128 letters, digits, underscores and hyphens. Leave the MCP tool out of the tools you pass.");
        }

        if (! is_array($schema) || ($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException("The [{$name}] MCP tool's inputSchema is an object schema (`type: object`), as MCP and the API take it.");
        }

        foreach (['name', 'description', 'input_schema'] as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException("The MCP tool's {$key} comes from its definition, not an option.");
            }
        }

        return new self($name, is_string($description) ? $description : null, $schema, $options, $send);
    }

    /**
     * The definition for the request's `tools`, with `{}` back wherever JSON Schema takes only an object: the server's
     * schema reaches PHP decoded as arrays, where an empty object is `[]`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $definition = parent::toArray();
        $definition['input_schema'] = self::objects($definition['input_schema']);

        return $definition;
    }

    /**
     * Sends a call to the server, and reads its result: the content as blocks (`structuredContent` as its JSON when the
     * result has no content; an empty object nested in it reads `[]`, as PHP decoded it), or a `ToolError` holding the
     * blocks when the server reports an error. The arguments are Claude's input, decoded into arrays, with `{}` back
     * wherever the schema declares an object; the client sends them as a JSON object (`(object) $arguments`), since an
     * input without arguments is `[]`.
     *
     * @param  array<array-key, mixed>  $input
     * @return string|list<array<string, mixed>>|null
     *
     * @throws ToolError
     * @throws UnsupportedMcpValueException
     */
    public function call(array $input): string|array|null
    {
        // a JSON object's names are strings: typed so here, while PHP keeps a name of digits as an int key, which
        // `(object)` sends as the name again
        $arguments = [];

        foreach (self::arguments($input, $this->inputSchema, $this->inputSchema) as $name => $value) {
            $arguments[(string) $name] = $value;
        }

        $result = ($this->send)($this->name, $arguments);
        $content = $result['content'] ?? [];

        if (! is_array($content) || ! array_is_list($content)) {
            throw new UnsupportedMcpValueException("The [{$this->name}] MCP tool's result has no content list.");
        }

        $blocks = array_map(fn (mixed $item): array => is_array($item) ? Mcp::content($item) : throw new UnsupportedMcpValueException('Unsupported MCP content type: '.get_debug_type($item)), $content);

        if (($result['isError'] ?? false) === true) {
            throw new ToolError($blocks === [] ? 'MCP tool reported an error' : $blocks);
        }

        // MCP's structured content is an object, which a server needn't repeat as text
        $structured = $result['structuredContent'] ?? null;

        if ($blocks === [] && is_array($structured)) {
            return $structured === [] ? '{}' : json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        return $blocks === [] ? null : $blocks;
    }

    /**
     * A schema with `{}` for each empty map of schemas, each empty schema, and an empty `default` or `const` of an
     * object, at any depth, read by the schema's structure: a property named like a keyword is still a property.
     */
    private static function objects(mixed $schema): mixed
    {
        if (! is_array($schema)) {
            return $schema;
        }

        if ($schema === []) {
            return new ArrayObject;
        }

        foreach ($schema as $keyword => $value) {
            if (! is_array($value)) {
                continue;
            }

            $schema[$keyword] = match (true) {
                // an empty map, or one whose names are 0, 1, ..., decodes as a list, which would encode as an array
                in_array($keyword, self::SCHEMA_MAPS, true) => array_is_list($value) ? new ArrayObject(array_map(self::objects(...), $value)) : array_map(self::objects(...), $value),
                in_array($keyword, self::SCHEMA_LISTS, true), $keyword === 'items' && $value !== [] && array_is_list($value) => array_map(self::objects(...), $value),
                in_array($keyword, self::SCHEMAS, true) => self::objects($value),
                in_array($keyword, ['default', 'const'], true) && $value === [] && self::isObject($schema) => new ArrayObject,
                default => $value,
            };
        }

        return $schema;
    }

    /**
     * Claude's input with `{}` back for each value the schema declares an object, at any depth: through `properties`
     * (else `additionalProperties`), `items` and `prefixItems`, a local `$ref`, and the branches of `anyOf`, `oneOf`
     * and `allOf`.
     *
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $root  the whole schema, for a `$ref`
     * @return array<array-key, mixed>
     */
    private static function arguments(array $input, array $schema, array $root): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $additional = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : [];

        foreach ($input as $name => $value) {
            $input[$name] = self::argument($value, is_array($properties[$name] ?? null) ? $properties[$name] : $additional, $root);
        }

        return $input;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $root
     */
    private static function argument(mixed $value, array $schema, array $root): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $object = self::branch($schema, $root, true);
        $array = self::branch($schema, $root, false);

        // an object, never an array: an empty one decodes as [], and one named 0, 1, ... as a list
        if (self::isObject($object) && ! self::isArray($array)) {
            $walked = self::arguments($value, $object, $root);

            return array_is_list($walked) ? new ArrayObject($walked) : $walked;
        }

        if (! array_is_list($value)) {
            return self::arguments($value, $object, $root);
        }

        $items = $array['items'] ?? null;
        $prefix = is_array($array['prefixItems'] ?? null) ? $array['prefixItems'] : (is_array($items) && array_is_list($items) ? $items : []);
        $items = is_array($items) && ! array_is_list($items) ? $items : [];

        foreach ($value as $index => $item) {
            $value[$index] = self::argument($item, is_array($prefix[$index] ?? null) ? $prefix[$index] : $items, $root);
        }

        return $value;
    }

    /**
     * The schema a value is read by: a local `$ref` followed, else the first branch of `anyOf`, `oneOf` or `allOf` that
     * declares an object (or an array), else the schema itself.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $root
     * @return array<array-key, mixed>
     */
    private static function branch(array $schema, array $root, bool $object, int $depth = 0): array
    {
        // a reference that leads back to itself ends here
        if ($depth > 16) {
            return $schema;
        }

        if (is_string($schema['$ref'] ?? null) && preg_match('~^#/(\$defs|definitions)/([^/]+)$~D', $schema['$ref'], $match) === 1) {
            $definitions = $root[$match[1]] ?? null;
            $target = is_array($definitions) ? ($definitions[strtr($match[2], ['~1' => '/', '~0' => '~'])] ?? null) : null;

            return is_array($target) ? self::branch($target, $root, $object, $depth + 1) : $schema;
        }

        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $candidate) {
                $candidate = is_array($candidate) ? self::branch($candidate, $root, $object, $depth + 1) : [];

                if ($object ? self::isObject($candidate) : self::isArray($candidate)) {
                    return $candidate;
                }
            }
        }

        return $schema;
    }

    /**
     * Whether a schema declares an object, and never an array.
     *
     * @param  array<array-key, mixed>  $schema
     */
    private static function isObject(array $schema): bool
    {
        return in_array('object', self::types($schema), true) && ! self::isArray($schema);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    private static function isArray(array $schema): bool
    {
        return in_array('array', self::types($schema), true);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function types(array $schema): array
    {
        return is_array($schema['type'] ?? null) ? $schema['type'] : [$schema['type'] ?? null];
    }
}
