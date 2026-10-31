<?php

declare(strict_types=1);

namespace Anthropic\Schema;

/**
 * Checks a reply against a JSON schema, for what constrained output doesn't guarantee: the constraints the sanitizer
 * moved into descriptions (bounds, lengths, item counts) and the ones the API takes but might not hold to. A string
 * enum matches without regard to case, as Claude can change it.
 *
 * @internal
 */
class Validator
{
    /**
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>|null  $root  the whole schema, for `$ref`
     * @return list<string> what's wrong, each with its path (`$.address.city: ...`), empty when nothing is
     */
    public static function errors(mixed $value, array $schema, string $path = '$', ?array $root = null): array
    {
        $root ??= $schema;

        if (is_string($schema['$ref'] ?? null)) {
            $target = self::resolve($schema['$ref'], $root);

            return $target === null ? ["{$path}: the schema's reference [{$schema['$ref']}] can't be resolved"] : self::errors($value, $target, $path, $root);
        }

        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
            if (is_array($part) && ($errors = self::errors($value, $part, $path, $root)) !== []) {
                return $errors;
            }
        }

        $options = $schema['anyOf'] ?? $schema['oneOf'] ?? null;

        if (is_array($options) && $options !== []) {
            foreach ($options as $option) {
                if (is_array($option) && self::errors($value, $option, $path, $root) === []) {
                    return [];
                }
            }

            return ["{$path}: matches none of the schemas it could be"];
        }

        if (isset($schema['type']) && ! self::isType($value, $schema['type'])) {
            $types = array_filter(self::types($schema), is_string(...));

            return ["{$path}: should be ".implode(' or ', $types).', '.get_debug_type($value).' given'];
        }

        if (array_key_exists('const', $schema) && ! self::inEnum($value, [$schema['const']])) {
            return ["{$path}: should be ".json_encode($schema['const'])];
        }

        if (is_array($schema['enum'] ?? null) && ! self::inEnum($value, $schema['enum'])) {
            return ["{$path}: should be one of ".json_encode(array_values($schema['enum']))];
        }

        return match (true) {
            is_string($value) => self::stringErrors($value, $schema, $path),
            is_int($value) || is_float($value) => self::numberErrors($value, $schema, $path),
            is_array($value) && self::isList($value, $schema) => self::listErrors($value, $schema, $path, $root),
            is_array($value) => self::objectErrors($value, $schema, $path, $root),
            default => [],
        };
    }

    /**
     * A value its schema validated, its strings in an `enum` or `const` given their declared case (Claude can change
     * it), through the same keywords `errors()` follows.
     *
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>|null  $root
     */
    public static function declared(mixed $value, array $schema, ?array $root = null): mixed
    {
        $root ??= $schema;

        if (is_string($schema['$ref'] ?? null)) {
            $target = self::resolve($schema['$ref'], $root);

            return $target === null ? $value : self::declared($value, $target, $root);
        }

        foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
            if (is_array($part)) {
                $value = self::declared($value, $part, $root);
            }
        }

        $options = $schema['anyOf'] ?? $schema['oneOf'] ?? null;

        if (is_array($options) && $options !== []) {
            foreach ($options as $option) {
                if (is_array($option) && self::errors($value, $option, '$', $root) === []) {
                    return self::declared($value, $option, $root);
                }
            }

            return $value;
        }

        if (is_string($value)) {
            $declared = [...(is_array($schema['enum'] ?? null) ? $schema['enum'] : []), ...(array_key_exists('const', $schema) ? [$schema['const']] : [])];

            if (in_array($value, $declared, true)) {
                return $value;
            }

            foreach ($declared as $option) {
                if (is_string($option) && self::sameText($value, $option)) {
                    return $option;
                }
            }

            return $value;
        }

        // a whole-number float where the schema takes an integer and no other number, as a class's int parameter gets it
        $types = self::types($schema);

        if (is_float($value) && in_array('integer', $types, true) && ! in_array('number', $types, true) && self::isType($value, 'integer')) {
            return (int) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if (self::isList($value, $schema)) {
            return is_array($schema['items'] ?? null) ? array_map(fn (mixed $item): mixed => self::declared($item, $schema['items'], $root), $value) : $value;
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        foreach ($value as $name => $item) {
            if (is_array($properties[$name] ?? null)) {
                $value[$name] = self::declared($item, $properties[$name], $root);
            }
        }

        return $value;
    }

    /**
     * Whether a decoded array is a list here: an empty `{}` decodes as `[]`, so a schema that takes an object, and no
     * list, reads it as one.
     *
     * @param  array<array-key, mixed>  $value
     * @param  array<array-key, mixed>  $schema
     *
     * @phpstan-assert-if-true list<mixed> $value
     */
    private static function isList(array $value, array $schema): bool
    {
        if (! isset($schema['type'])) {
            return array_is_list($value) && ! isset($schema['properties']) && ! isset($schema['required']) && ! isset($schema['additionalProperties']);
        }

        $types = self::types($schema);

        return array_is_list($value) && (! in_array('object', $types, true) || in_array('array', $types, true));
    }

    /**
     * The schema's `type` as a list, one type or several; empty when it has none.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>
     */
    private static function types(array $schema): array
    {
        $type = $schema['type'] ?? [];

        return is_array($type) ? $type : [$type];
    }

    /**
     * Whether two strings are the same text without regard to case, for any script (PCRE's Unicode case folding, so
     * mbstring isn't needed).
     *
     * @internal
     */
    public static function sameText(string $value, string $other): bool
    {
        return $value === $other || preg_match('/^'.preg_quote($other, '/').'$/iuD', $value) === 1;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return list<string>
     */
    private static function stringErrors(string $value, array $schema, string $path): array
    {
        $errors = [];
        $length = (int) preg_match_all('/./su', $value);

        if (is_int($schema['minLength'] ?? null) && $length < $schema['minLength']) {
            $errors[] = "{$path}: should be at least {$schema['minLength']} characters";
        }

        if (is_int($schema['maxLength'] ?? null) && $length > $schema['maxLength']) {
            $errors[] = "{$path}: should be at most {$schema['maxLength']} characters";
        }

        // a pattern that doesn't compile can't be checked here; the API checks it as Claude writes
        if (is_string($schema['pattern'] ?? null) && @preg_match("\x01{$schema['pattern']}\x01u", $value) === 0) {
            $errors[] = "{$path}: should match {$schema['pattern']}";
        }

        if (is_string($schema['format'] ?? null) && ! self::isFormat($value, $schema['format'])) {
            $errors[] = "{$path}: should be a {$schema['format']}";
        }

        return $errors;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return list<string>
     */
    private static function numberErrors(int|float $value, array $schema, string $path): array
    {
        $errors = [];
        $number = fn (string $key): int|float|null => is_int($schema[$key] ?? null) || is_float($schema[$key] ?? null) ? $schema[$key] : null;

        if (($minimum = $number('minimum')) !== null && $value < $minimum) {
            $errors[] = "{$path}: should be at least {$minimum}";
        }

        if (($maximum = $number('maximum')) !== null && $value > $maximum) {
            $errors[] = "{$path}: should be at most {$maximum}";
        }

        if (($bound = $number('exclusiveMinimum')) !== null && $value <= $bound) {
            $errors[] = "{$path}: should be more than {$bound}";
        }

        if (($bound = $number('exclusiveMaximum')) !== null && $value >= $bound) {
            $errors[] = "{$path}: should be less than {$bound}";
        }

        if (($step = $number('multipleOf')) !== null && $step != 0) {
            $ratio = $value / $step;

            if (is_int($value) && is_int($step) ? $value % $step !== 0 : abs($ratio - round($ratio)) > 1e-9 * max(1.0, abs($ratio))) {
                $errors[] = "{$path}: should be a multiple of {$step}";
            }
        }

        return $errors;
    }

    /**
     * @param  list<mixed>  $value
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $root
     * @return list<string>
     */
    private static function listErrors(array $value, array $schema, string $path, array $root): array
    {
        $errors = [];

        if (is_int($schema['minItems'] ?? null) && count($value) < $schema['minItems']) {
            $errors[] = "{$path}: should have at least {$schema['minItems']} items";
        }

        if (is_int($schema['maxItems'] ?? null) && count($value) > $schema['maxItems']) {
            $errors[] = "{$path}: should have at most {$schema['maxItems']} items";
        }

        if (($schema['uniqueItems'] ?? false) === true && count(array_unique(array_map(fn (mixed $item): string => (string) json_encode(self::canonical($item)), $value))) < count($value)) {
            $errors[] = "{$path}: should have no item twice";
        }

        if (is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $errors = [...$errors, ...self::errors($item, $schema['items'], "{$path}[{$index}]", $root)];
            }
        }

        return $errors;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $root
     * @return list<string>
     */
    private static function objectErrors(array $value, array $schema, string $path, array $root): array
    {
        $errors = [];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (is_string($name) && ! array_key_exists($name, $value)) {
                $errors[] = "{$path}.{$name}: is required";
            }
        }

        if (is_int($schema['minProperties'] ?? null) && count($value) < $schema['minProperties']) {
            $errors[] = "{$path}: should have at least {$schema['minProperties']} properties";
        }

        if (is_int($schema['maxProperties'] ?? null) && count($value) > $schema['maxProperties']) {
            $errors[] = "{$path}: should have at most {$schema['maxProperties']} properties";
        }

        foreach ($value as $name => $item) {
            if (is_array($properties[$name] ?? null)) {
                $errors = [...$errors, ...self::errors($item, $properties[$name], "{$path}.{$name}", $root)];
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $errors[] = "{$path}.{$name}: isn't a property of the schema";
            }
        }

        return $errors;
    }

    private static function isType(mixed $value, mixed $type): bool
    {
        if (is_array($type)) {
            return array_filter($type, fn (mixed $one): bool => self::isType($value, $one)) !== [];
        }

        return match ($type) {
            'string' => is_string($value),
            // a whole-number float within an int's range, so it can be built as one
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && $value >= -9.2233720368547758E18 && $value < 9.2233720368547758E18),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            default => true,
        };
    }

    /**
     * @param  array<array-key, mixed>  $enum
     */
    private static function inEnum(mixed $value, array $enum): bool
    {
        foreach ($enum as $option) {
            if ($value === $option
                || (is_string($value) && is_string($option) && self::sameText($value, $option))
                || ((is_int($value) || is_float($value)) && (is_int($option) || is_float($option)) && $value == $option)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a string is in a format, checked loosely where the API's own check (as Claude writes) can let more
     * through: an address with one `@` and no space, a URI with a scheme.
     */
    private static function isFormat(string $value, string $format): bool
    {
        return match ($format) {
            'email' => preg_match('/^[^\s@]+@[^\s@]+$/uD', $value) === 1,
            'uri' => preg_match('/^[a-z][a-z0-9+.-]*:\S+$/iD', $value) === 1,
            'uuid' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1,
            'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'hostname' => filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
            'date' => self::isDate($value),
            'time' => self::isTime($value),
            'date-time' => self::isDateTime($value),
            'duration' => preg_match('/^P(?!$)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?$/D', $value) === 1,
            default => true,
        };
    }

    /**
     * A value with its objects' keys sorted, so two objects that differ only in key order compare the same.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    /**
     * A `YYYY-MM-DD` that is a day of the calendar.
     */
    private static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) === 1 && checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }

    /**
     * An `HH:MM:SS` (a leap second allowed), with an optional fraction and offset.
     */
    private static function isTime(string $value): bool
    {
        return preg_match('/^(\d{2}):(\d{2}):(\d{2})(\.\d+)?(Z|[+-](\d{2}):(\d{2}))?$/iD', $value, $match) === 1
            && (int) $match[1] < 24 && (int) $match[2] < 60 && (int) $match[3] < 61
            && (int) ($match[6] ?? 0) < 24 && (int) ($match[7] ?? 0) < 60;
    }

    /**
     * A date and a time, a `T` or a space between them.
     */
    private static function isDateTime(string $value): bool
    {
        $parts = preg_split('/[T ]/i', $value, 2);

        return is_array($parts) && count($parts) === 2 && self::isDate($parts[0]) && self::isTime($parts[1]);
    }

    /**
     * A `#/...` reference within the schema, as `$defs` and `definitions` hold them.
     *
     * @param  array<array-key, mixed>  $root
     * @return array<array-key, mixed>|null
     */
    private static function resolve(string $ref, array $root): ?array
    {
        if (! str_starts_with($ref, '#')) {
            return null;
        }

        $node = $root;

        foreach (array_filter(explode('/', substr($ref, 1)), fn (string $part): bool => $part !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);

            if (! is_array($node) || ! array_key_exists($part, $node)) {
                return null;
            }

            $node = $node[$part];
        }

        return is_array($node) ? $node : null;
    }
}
