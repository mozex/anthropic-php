<?php

declare(strict_types=1);

namespace Anthropic\Schema;

use ArrayObject;
use JsonException;
use stdClass;

/**
 * `{}` put back in a JSON Schema the client holds as arrays, where decoding JSON turned each empty object into `[]`,
 * which the API refuses in a tool's schema (`properties: []` is a 400, at the top and nested). Read by the schema's
 * structure, so a property named like a keyword is still a property.
 *
 * @internal for tool definitions, replies and message threads
 */
class EmptyObjects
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
     * The blocks that call a tool.
     */
    public const CALLS = ['tool_use', 'server_tool_use', 'mcp_tool_use'];

    /**
     * A schema with `{}` for each empty map of schemas, each empty schema, and an empty `default` or `const` of an
     * object, at any depth below it; the schema itself stays an array.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $schema
     * @return array<TKey, mixed>
     */
    public static function schema(array $schema): array
    {
        foreach ($schema as $keyword => $value) {
            if (! is_array($value)) {
                continue;
            }

            $schema[$keyword] = match (true) {
                // an empty map, or one whose names are 0, 1, ..., decodes as a list, which would encode as an array
                in_array($keyword, self::SCHEMA_MAPS, true) => array_is_list($value) ? new ArrayObject(array_map(self::walk(...), $value)) : array_map(self::walk(...), $value),
                in_array($keyword, self::SCHEMA_LISTS, true), $keyword === 'items' && $value !== [] && array_is_list($value) => array_map(self::walk(...), $value),
                in_array($keyword, self::SCHEMAS, true) => self::walk($value),
                in_array($keyword, ['default', 'const'], true) && $value === [] && self::isObject($schema) => new ArrayObject,
                default => $value,
            };
        }

        return $schema;
    }

    /**
     * A tool definition with `{}` back in its schema: a custom tool's `input_schema`, the `definition` a tool change
     * wraps (`{type: tool_definition, definition}`), and the pinned `tools` of an MCP toolset.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $tool
     * @return array<TKey, mixed>
     */
    public static function definition(array $tool): array
    {
        if (is_array($tool['input_schema'] ?? null)) {
            $tool['input_schema'] = self::schema($tool['input_schema']);
        }

        if (is_array($tool['definition'] ?? null)) {
            $tool['definition'] = self::definition($tool['definition']);
        }

        if (($tool['type'] ?? null) === 'mcp_toolset' && is_array($tool['tools'] ?? null)) {
            $tool['tools'] = array_map(self::anyDefinition(...), $tool['tools']);
        }

        return $tool;
    }

    /**
     * `definition()` for a value that may not be one.
     */
    public static function anyDefinition(mixed $tool): mixed
    {
        return is_array($tool) ? self::definition($tool) : $tool;
    }

    /**
     * An array with every `ArrayObject` in it, at any depth, an array again: the plain arrays JSON or a cache that
     * unserializes no classes holds.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $value
     * @return array<TKey, mixed>
     */
    public static function plain(array $value): array
    {
        return array_map(self::plainValue(...), $value);
    }

    /**
     * A copy of a value, with `ArrayObject`s of its own: one handed out can be written to, and writes to whoever holds it.
     */
    public static function copy(mixed $value): mixed
    {
        return match (true) {
            $value instanceof ArrayObject => new ArrayObject(array_map(self::copy(...), $value->getArrayCopy())),
            is_array($value) => array_map(self::copy(...), $value),
            default => $value,
        };
    }

    /**
     * A reply's content decoded into arrays, with the `input` of each tool call as `decode()` gives it: sent back with
     * `[]` for a nested `{}`, it no longer is what Claude wrote, and the API refuses the thinking after it. Nothing else
     * changes, and a content whose inputs lose nothing isn't decoded twice.
     *
     * @param  array<array-key, mixed>  $content
     * @param  string  $json  what the reply was decoded from
     * @param  string  ...$path  where the reply is in it, when it isn't the whole of it
     * @return array<array-key, mixed>
     */
    public static function inputs(array $content, string $json, string ...$path): array
    {
        $calls = array_filter($content, fn (mixed $block): bool => is_array($block)
            && in_array($block['type'] ?? null, self::CALLS, true) && is_array($block['input'] ?? null) && $block['input'] !== []);

        // an object that's empty, or whose first name is 0, is what an array can't tell from a list
        if ($calls === [] || preg_match('/\{\s*(?:\}|"0"\s*:)/', $json) !== 1) {
            return $content;
        }

        $decoded = self::decode($json);

        foreach ([...$path, 'content'] as $key) {
            $decoded = is_array($decoded) ? $decoded[$key] ?? null : null;
        }

        foreach ($calls as $index => $block) {
            $whole = is_array($decoded) ? $decoded[$index] ?? null : null;

            if (is_array($block) && is_array($whole)) {
                $content[$index] = [...$block, 'input' => $whole['input'] ?? null];
            }
        }

        return $content;
    }

    /**
     * Whether a schema declares an object, and never an array.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function isObject(array $schema): bool
    {
        return in_array('object', self::types($schema), true) && ! self::isArray($schema);
    }

    /**
     * @param  array<array-key, mixed>  $schema
     */
    public static function isArray(array $schema): bool
    {
        return in_array('array', self::types($schema), true);
    }

    /**
     * JSON decoded into arrays, with each object that's empty (or named 0, 1, ..., which an array would make a list)
     * an `ArrayObject`, so it encodes as the same object again. JSON with a name PHP's objects can't have (one that starts
     * with a NUL) decodes into plain arrays.
     *
     * @throws JsonException
     */
    public static function decode(string $json): mixed
    {
        try {
            return self::fromObjects(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
        } catch (JsonException $e) {
            return $e->getCode() === JSON_ERROR_INVALID_PROPERTY_NAME ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : throw $e;
        }
    }

    /**
     * `plain()` for a value that may not be an array.
     */
    public static function plainValue(mixed $value): mixed
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }

        return is_array($value) ? self::plain($value) : $value;
    }

    private static function walk(mixed $schema): mixed
    {
        return match (true) {
            ! is_array($schema) => $schema,
            $schema === [] => new ArrayObject,
            default => self::schema($schema),
        };
    }

    private static function fromObjects(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $members = array_map(self::fromObjects(...), get_object_vars($value));

            return array_is_list($members) ? new ArrayObject($members) : $members;
        }

        return is_array($value) ? array_map(self::fromObjects(...), $value) : $value;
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
