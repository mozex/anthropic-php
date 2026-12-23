<?php

declare(strict_types=1);

namespace Anthropic\Schema;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Schema\Attributes\Constraints;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Schema\Attributes\ListOf;
use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use UnitEnum;

/**
 * A class's JSON schema, from its constructor's parameters, and the class built back from a reply. Each parameter is a
 * property: `string`, `int`, `float`, `bool`, a backed enum, a `DateTimeInterface` (a `date-time` string), another
 * such class, or an `array` typed by `#[ListOf]` or a `@param list<...>` (a scalar or a fully qualified class). One
 * that has a default is optional, so a reply can leave it out, and one that's nullable (with no default, or null) is what
 * the schema is for: `ARGUMENT`, `SENT` or `CHECKED`. `#[Description]` and `#[Constraints]` add to its schema.
 *
 * @internal
 */
class ClassSchema
{
    /**
     * A tool's arguments: a nullable one is optional, and its schema says nothing of null, since Claude leaves an argument out.
     */
    public const ARGUMENT = 'argument';

    /**
     * What Claude writes structured output to: a nullable property is required and can be null, as the docs ask for, since
     * Claude can skip an optional property whose value the input has.
     */
    public const SENT = 'sent';

    /**
     * What a reply is checked against: a nullable property can be null, or missing.
     */
    public const CHECKED = 'checked';

    private const SCALARS = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean'];

    /**
     * @param  class-string  $class
     * @param  self::ARGUMENT|self::SENT|self::CHECKED  $for
     * @param  array<class-string, true>  $visiting  the classes above this one, so a class that holds itself throws
     * @return array<string, mixed>
     */
    public static function of(string $class, string $for = self::ARGUMENT, array $visiting = []): array
    {
        if (isset($visiting[$class])) {
            throw new InvalidArgumentException("[{$class}] holds itself: the API takes no recursive schema.");
        }

        $visiting[$class] = true;
        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable()) {
            throw new InvalidArgumentException("[{$class}] can't be built from a reply: it can't be instantiated (abstract, an interface, an enum or a constructor that isn't public).");
        }

        $constructor = $reflection->getConstructor();
        ['properties' => $properties, 'required' => $required] = $constructor === null ? ['properties' => [], 'required' => []] : self::parameters($constructor, $class, $for, $visiting);

        if ($properties === []) {
            throw new InvalidArgumentException("[{$class}] needs constructor parameters to make a schema of.");
        }

        return [
            'type' => 'object',
            ...self::description($reflection->getAttributes(Description::class)),
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * A function's parameters as an object's properties, each as `of()` makes a constructor's: a tool's input from its
     * `__invoke()` or closure.
     *
     * @param  string  $owner  what the parameters belong to, for the errors (`App\Tools\GetWeather`, `get_weather`)
     * @param  self::ARGUMENT|self::SENT|self::CHECKED  $for
     * @param  array<class-string, true>  $visiting
     * @param  string|null  $except  a parameter the schema leaves out: what the caller gives itself
     * @return array{properties: array<string, array<string, mixed>>, required: list<string>}
     */
    public static function parameters(ReflectionFunctionAbstract $function, string $owner, string $for = self::ARGUMENT, array $visiting = [], ?string $except = null): array
    {
        $properties = [];
        $required = [];

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->getName() === $except) {
                continue;
            }

            if ($parameter->isVariadic()) {
                throw new InvalidArgumentException("[{$owner}::\${$parameter->getName()}] is variadic: a schema property holds one value, so make it an array.");
            }

            $property = self::property($owner, $parameter, $for, $visiting);
            // null is what it's left at, so asking for null loses nothing; a default of its own would be
            $nullable = $for !== self::ARGUMENT && $parameter->allowsNull() && (! $parameter->isDefaultValueAvailable() || $parameter->getDefaultValue() === null);
            $properties[$parameter->getName()] = $nullable ? self::orNull($property) : $property;

            if ($nullable ? $for === self::SENT : ! $parameter->isOptional() && ! $parameter->allowsNull()) {
                $required[] = $parameter->getName();
            }
        }

        return ['properties' => $properties, 'required' => $required];
    }

    /**
     * A property's schema that takes null too.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function orNull(array $schema): array
    {
        $schema['type'] = [$schema['type'] ?? 'string', 'null'];

        if (is_array($schema['enum'] ?? null)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /**
     * How many properties of a class's schema take null through a list of types, nested ones too: the API counts them. An
     * enum's go without one.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function nullables(array $schema): int
    {
        $count = is_array($schema['type'] ?? null) && ! isset($schema['enum']) ? 1 : 0;

        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $property) {
            $count += is_array($property) ? self::nullables($property) : 0;
        }

        return $count + (is_array($schema['items'] ?? null) ? self::nullables($schema['items']) : 0);
    }

    /**
     * The class, built from a reply the schema validated.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<array-key, mixed>  $data
     * @return T
     */
    public static function hydrate(string $class, array $data): object
    {
        $constructor = (new ReflectionClass($class))->getConstructor();

        return new $class(...($constructor === null ? [] : self::arguments($constructor, $data)));
    }

    /**
     * A function's named arguments from data its parameters' schema validated, each built as `hydrate()` builds a
     * constructor's: a missing nullable one `null`, a missing defaulted one left to its default.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    public static function arguments(ReflectionFunctionAbstract $function, array $data): array
    {
        $arguments = [];

        foreach ($function->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $data)) {
                $arguments[$name] = self::value($parameter, $data[$name]);
            } elseif (! $parameter->isOptional() && $parameter->allowsNull()) {
                $arguments[$name] = null;
            }
        }

        return $arguments;
    }

    /**
     * @param  self::ARGUMENT|self::SENT|self::CHECKED  $for
     * @param  array<class-string, true>  $visiting
     * @return array<string, mixed>
     */
    private static function property(string $class, ReflectionParameter $parameter, string $for, array $visiting): array
    {
        $type = self::type($class, $parameter);
        $schema = $type === 'array'
            ? ['type' => 'array', 'items' => self::schemaOf(self::itemType($class, $parameter), $class, $parameter, $for, $visiting)]
            : self::schemaOf($type, $class, $parameter, $for, $visiting);

        $constraints = $parameter->getAttributes(Constraints::class)[0] ?? null;
        $schema = [...$schema, ...self::description($parameter->getAttributes(Description::class)), ...($constraints?->newInstance()->toArray() ?? [])];

        $default = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;

        if ($default instanceof BackedEnum || is_scalar($default)) {
            $schema['default'] = $default instanceof BackedEnum ? $default->value : $default;
        }

        return $schema;
    }

    /**
     * @param  self::ARGUMENT|self::SENT|self::CHECKED  $for
     * @param  array<class-string, true>  $visiting
     * @return array<string, mixed>
     */
    private static function schemaOf(string $type, string $class, ReflectionParameter $parameter, string $for, array $visiting): array
    {
        if (isset(self::SCALARS[$type])) {
            return ['type' => self::SCALARS[$type]];
        }

        // a subclass is built through createFromInterface(), which skips its constructor, so only an abstract one can't be
        if (strcasecmp($type, DateTimeInterface::class) === 0
            || ((is_a($type, DateTime::class, true) || is_a($type, DateTimeImmutable::class, true)) && ! (new ReflectionClass($type))->isAbstract())) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if (is_a($type, DateTimeInterface::class, true)) {
            throw new InvalidArgumentException("[{$class}::\${$parameter->getName()}] is a [{$type}], which a reply can't be built as: use DateTimeInterface, DateTimeImmutable, DateTime or a class extending one.");
        }

        if (enum_exists($type)) {
            $enum = new ReflectionEnum($type);

            if (! $enum->isBacked()) {
                throw new InvalidArgumentException("[{$class}::\${$parameter->getName()}] is a pure enum: only a backed enum has values a schema can list.");
            }

            /** @var class-string<BackedEnum> $type */
            $values = array_map(fn (BackedEnum $case): int|string => $case->value, $type::cases());

            return ['type' => is_int($values[0] ?? null) ? 'integer' : 'string', 'enum' => $values];
        }

        if (class_exists($type)) {
            return self::of($type, $for, $visiting);
        }

        throw new InvalidArgumentException("[{$class}::\${$parameter->getName()}] is a [{$type}], which has no schema: use a scalar, a backed enum, a date, a class or a typed array.");
    }

    /**
     * The parameter's one type, its null left out.
     */
    private static function type(string $class, ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        $types = match (true) {
            $type instanceof ReflectionUnionType => $type->getTypes(),
            $type === null => [],
            default => [$type],
        };
        $names = [];

        foreach ($types as $named) {
            if ($named instanceof ReflectionNamedType && $named->getName() !== 'null') {
                $names[] = $named->getName();
            }
        }

        if (count($names) !== 1 || $names[0] === 'mixed') {
            throw new InvalidArgumentException("[{$class}::\${$parameter->getName()}] needs one type, besides null, for a schema.");
        }

        return $names[0];
    }

    /**
     * What an array holds: `#[ListOf]`, else `list<...>`, `non-empty-list<...>`, `array<int, ...>` or `...[]` (with or
     * without `|null`) from the constructor's `@param`, a scalar or a fully qualified class (a short name can't be
     * resolved without the file's imports).
     */
    private static function itemType(string $class, ReflectionParameter $parameter): string
    {
        $listOf = $parameter->getAttributes(ListOf::class)[0] ?? null;

        if ($listOf !== null) {
            return self::normalize($listOf->newInstance()->type);
        }

        $doc = (string) $parameter->getDeclaringFunction()->getDocComment();
        $name = preg_quote($parameter->getName(), '/');

        if (preg_match('/@param\s+\??(?:null\|)?(?:(?:non-empty-)?list<\s*([\\\\\w]+)\s*>|array<\s*int\s*,\s*([\\\\\w]+)\s*>|([\\\\\w]+)\[\])(?:\|null)?\s+\$'.$name.'\b/', $doc, $match) === 1) {
            $item = self::normalize(match (true) {
                $match[1] !== '' => $match[1],
                $match[2] !== '' => $match[2],
                default => $match[3] ?? '',
            });

            if (isset(self::SCALARS[$item]) || class_exists($item) || enum_exists($item)) {
                return $item;
            }
        }

        throw new InvalidArgumentException("[{$class}::\${$parameter->getName()}] is an array: say what it holds with #[ListOf(Item::class)] or a @param list<...> of a scalar or a fully qualified class.");
    }

    private static function normalize(string $type): string
    {
        $type = ltrim($type, '\\');

        return match ($type) {
            'integer' => 'int',
            'boolean' => 'bool',
            'double' => 'float',
            default => $type,
        };
    }

    /**
     * A reply's value as the parameter's type: a nested class built, an enum from its value (matched without regard to
     * case, as Claude can change it; an int-backed one from a whole-number float too), a date parsed as the parameter's
     * class, a whole number for a `float`, and a whole-number float (`5.0`) for an `int`.
     */
    private static function value(ReflectionParameter $parameter, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $class = $parameter->getDeclaringClass()?->getName() ?? '';
        $type = self::type($class, $parameter);

        if ($type === 'array' && is_array($value)) {
            $item = self::itemType($class, $parameter);

            return array_map(fn (mixed $element): mixed => self::cast($item, $element), $value);
        }

        return self::cast($type, $value);
    }

    private static function cast(string $type, mixed $value): mixed
    {
        return match (true) {
            $value === null => null,
            $type === 'float' && is_int($value) => (float) $value,
            $type === 'int' && is_float($value) => (int) $value,
            (is_a($type, DateTime::class, true) || is_a($type, DateTimeImmutable::class, true)) && is_string($value) => $type::createFromInterface(new DateTimeImmutable($value)),
            strcasecmp($type, DateTimeInterface::class) === 0 && is_string($value) => new DateTimeImmutable($value),
            enum_exists($type) && (is_string($value) || is_int($value)) => self::enumCase($type, $value),
            // a whole float an integer enum's schema took (`2.0`), within an int's range as the validator checks
            enum_exists($type) && is_float($value) && floor($value) === $value && $value >= -9.2233720368547758E18 && $value < 9.2233720368547758E18 => self::enumCase($type, (int) $value),
            class_exists($type) && is_array($value) => self::hydrate($type, $value),
            default => $value,
        };
    }

    /**
     * @param  class-string<UnitEnum>  $type
     */
    private static function enumCase(string $type, int|string $value): mixed
    {
        $cases = array_filter($type::cases(), fn (UnitEnum $case): bool => $case instanceof BackedEnum);

        foreach ($cases as $case) {
            if ($case->value === $value) {
                return $case;
            }
        }

        foreach ($cases as $case) {
            if (is_string($value) && is_string($case->value) && Validator::sameText($value, $case->value)) {
                return $case;
            }
        }

        return $value;
    }

    /**
     * @param  list<ReflectionAttribute<Description>>  $attributes
     * @return array{description?: string}
     */
    private static function description(array $attributes): array
    {
        return $attributes === [] ? [] : ['description' => $attributes[0]->newInstance()->description];
    }
}
