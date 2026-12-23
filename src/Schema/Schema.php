<?php

declare(strict_types=1);

namespace Anthropic\Schema;

use Anthropic\Exceptions\InvalidArgumentException;

/**
 * JSON schemas for structured output: `Schema::format(Person::class)` is the `output_config.format` that makes Claude
 * answer as a `Person`, and `$response->parse(Person::class)` builds one from the reply. A class's schema comes from
 * its constructor (see `ClassSchema`), sanitized for the API: the keywords it refuses move into the description, and
 * every object gets `additionalProperties: false`. `parse()` then checks the reply against the schema as written, so
 * every constraint holds.
 *
 * A nullable property is sent as required and allowing null: the docs ask for it, since Claude can skip an optional
 * property whose value the input has. The API takes 16 of those a request up to Claude 5.5, so a class with more, those of
 * the classes it holds counted, sends them all as optional.
 */
class Schema
{
    /**
     * The string formats the API takes.
     */
    public const FORMATS = ['date-time', 'time', 'date', 'duration', 'email', 'hostname', 'uri', 'ipv4', 'ipv6', 'uuid'];

    /**
     * The properties that take null through a list of types the API allows in a request, up to Claude 5.5.
     */
    private const MAX_NULLABLES = 16;

    /**
     * The keywords `sanitize()` leaves where they are. It moves every other into the description: JSON Schema's constraints
     * the API refuses (`minimum`, `maxLength`, `uniqueItems`), and what isn't JSON Schema's (OpenAPI's `nullable`, a custom
     * `x-order`), most of which models later than Claude 5.5 refuse.
     */
    private const KEYWORDS = [
        '$schema', '$id', '$ref', '$defs', '$comment', '$anchor', '$dynamicRef', '$dynamicAnchor', '$recursiveRef', '$recursiveAnchor', '$vocabulary', 'definitions',
        'type', 'enum', 'const', 'required', 'properties', 'additionalProperties', 'patternProperties', 'propertyNames', 'unevaluatedProperties', 'dependentRequired', 'dependentSchemas', 'dependencies',
        'items', 'additionalItems', 'prefixItems', 'unevaluatedItems', 'contains', 'minContains', 'maxContains', 'minItems',
        'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else',
        'pattern', 'format', 'contentEncoding', 'contentMediaType', 'contentSchema',
        'title', 'description', 'default', 'examples', 'deprecated', 'readOnly', 'writeOnly',
    ];

    /**
     * The `output_config.format` for a class (its schema sanitized) or a schema of your own (sent as it is, as the
     * docs say a raw schema is; `sanitize()` it yourself if it needs it).
     *
     * @param  class-string|array<array-key, mixed>  $schema
     * @return array{type: 'json_schema', schema: array<array-key, mixed>}
     */
    public static function format(string|array $schema): array
    {
        return ['type' => 'json_schema', 'schema' => is_string($schema) ? self::sanitize(self::ofClass($schema, ClassSchema::SENT)) : $schema];
    }

    /**
     * A class's schema as written, every constraint in it, as `parse()` checks a reply against it: a nullable property can
     * be null or left out, where `format()` asks Claude for it.
     *
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    public static function of(string $class): array
    {
        return self::ofClass($class, ClassSchema::CHECKED);
    }

    /**
     * @param  class-string  $class
     * @param  ClassSchema::SENT|ClassSchema::CHECKED  $for
     * @return array<string, mixed>
     */
    private static function ofClass(string $class, string $for): array
    {
        $schema = ClassSchema::of($class, $for);

        return ClassSchema::nullables($schema) > self::MAX_NULLABLES ? ClassSchema::of($class) : $schema;
    }

    /**
     * The schema as the API takes it, as the official SDKs transform one: the keywords it refuses removed and added to
     * the description (`{minimum: 0, maximum: 150}`), as are a format it doesn't support, `minItems` above 1 and any keyword
     * that isn't JSON Schema's; every object `additionalProperties: false`; a `oneOf` made an `anyOf`, which the API takes;
     * a list of types dropped beside an `enum` or `const`, whose values say as much and which the API refuses with one.
     * Nested objects, items, unions and `$defs` too.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $schema): array
    {
        $notes = [];

        foreach ($schema as $key => $value) {
            if (! in_array($key, self::KEYWORDS, true)
                || ($key === 'minItems' && is_int($value) && $value > 1)
                || ($key === 'format' && ! in_array($value, self::FORMATS, true))) {
                $notes[] = "{$key}: ".json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                unset($schema[$key]);
            }
        }

        if ($notes !== []) {
            $description = is_string($schema['description'] ?? null) && $schema['description'] !== '' ? $schema['description']."\n\n" : '';
            $schema['description'] = $description.'{'.implode(', ', $notes).'}';
        }

        if (($schema['type'] ?? null) === 'object' || (is_array($schema['type'] ?? null) && in_array('object', $schema['type'], true)) || isset($schema['properties'])) {
            $schema['additionalProperties'] = false;
        }

        if (is_array($schema['type'] ?? null) && (isset($schema['enum']) || array_key_exists('const', $schema))) {
            unset($schema['type']);
        }

        // as the official Python SDK's transform does: a oneOf becomes the anyOf, or goes beside one
        if (array_key_exists('oneOf', $schema)) {
            $schema['anyOf'] ??= $schema['oneOf'];
            unset($schema['oneOf']);
        }

        foreach (['properties', '$defs', 'definitions', 'anyOf', 'allOf'] as $key) {
            if (is_array($schema[$key] ?? null)) {
                $schema[$key] = array_map(fn (mixed $child): mixed => is_array($child) ? self::sanitize($child) : $child, $schema[$key]);
            }
        }

        if (is_array($schema['items'] ?? null)) {
            // a tuple lists a schema for each position
            $schema['items'] = $schema['items'] !== [] && array_is_list($schema['items'])
                ? array_map(fn (mixed $child): mixed => is_array($child) ? self::sanitize($child) : $child, $schema['items'])
                : self::sanitize($schema['items']);
        }

        return $schema;
    }

    /**
     * What's wrong with a value against a schema, each with its path; empty when nothing is. A tool call's `input` from
     * `toArray()`, whose empty objects are `ArrayObject`s, is read as arrays.
     *
     * @param  class-string|array<array-key, mixed>  $schema
     * @return list<string>
     */
    public static function errors(mixed $value, string|array $schema): array
    {
        return Validator::errors(EmptyObjects::plainValue($value), is_string($schema) ? self::of($schema) : $schema);
    }

    /**
     * A value its schema validated, as the schema declares it: a class built from its data, or for a schema array, the
     * value with its `enum` and `const` strings in their declared case (Claude can change it).
     *
     * @template T of object
     *
     * @param  class-string<T>|array<array-key, mixed>  $schema
     * @return ($schema is class-string<T> ? T : mixed)
     */
    public static function hydrate(string|array $schema, mixed $value): mixed
    {
        if (is_array($schema)) {
            return Validator::declared($value, $schema);
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException("[{$schema}] is built from an object, ".get_debug_type($value).' given.');
        }

        return ClassSchema::hydrate($schema, $value);
    }
}
