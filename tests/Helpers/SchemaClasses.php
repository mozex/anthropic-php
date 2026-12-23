<?php

declare(strict_types=1);

use Anthropic\Schema\Attributes\Constraints;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Schema\Attributes\ListOf;

// The classes the schema and structured output tests build schemas of.

/**
 * The structured outputs page's contact extraction, as a class.
 */
class SchemaContact
{
    public function __construct(
        public string $name,
        public string $email,
        public string $plan_interest,
        public bool $demo_requested,
    ) {}
}

/**
 * The page's property ordering example: two required properties, two optional ones.
 */
class SchemaOrderedContact
{
    public function __construct(
        public ?string $notes,
        public string $name,
        public string $email,
        public ?int $age = null,
    ) {}
}

enum SchemaPlan: string
{
    case Free = 'free';
    case Enterprise = 'Enterprise';
}

enum SchemaPriority: int
{
    case Low = 1;
    case High = 2;
}

class SchemaPriorities
{
    public function __construct(
        public SchemaPriority $main,
        #[ListOf(SchemaPriority::class)] public array $others,
        public ?SchemaPriority $fallback = null,
    ) {}
}

enum SchemaPure
{
    case One;
}

class SchemaCompany
{
    public function __construct(public string $name) {}
}

#[Description('A lead from an email')]
class SchemaLead
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        #[Description('Their full name')] public string $name,
        #[Constraints(format: 'email')] public string $email,
        public SchemaPlan $plan,
        public SchemaPriority $priority,
        public SchemaCompany $company,
        #[ListOf(SchemaCompany::class)] public array $previous,
        public array $tags,
        public DateTimeImmutable $contacted_at,
        #[Constraints(minimum: 1, maximum: 500)] public int $seats = 1,
        public float $score = 0.0,
    ) {}
}

class SchemaRecursive
{
    public function __construct(public string $name, public ?SchemaRecursive $parent = null) {}
}

/**
 * The contact, with its plan an enum.
 */
class StructuredContact
{
    public function __construct(
        public string $name,
        public string $email,
        public SchemaPlan $plan_interest,
        public bool $demo_requested,
    ) {}
}

class SchemaMoment extends DateTimeImmutable {}

abstract class SchemaAbstractMoment extends DateTimeImmutable {}

interface SchemaMomentInterface extends DateTimeInterface {}

class SchemaDates
{
    public function __construct(public SchemaMoment $moment, public DateTime $mutable, public DateTimeInterface $any) {}
}

abstract class SchemaAbstract
{
    public function __construct(public string $name) {}
}

enum SchemaUnit: string
{
    case Mega = 'M';
    case Milli = 'm';
}

class SchemaReading
{
    public function __construct(public SchemaUnit $unit) {}
}

class SchemaTagged
{
    /**
     * @param  non-empty-list<string>  $names
     * @param  array<int, SchemaCompany>  $companies
     * @param  list<string>|null  $tags
     * @param  ?list<int>  $counts
     * @param  SchemaCompany[]|null  $more
     * @param  null|list<bool>  $flags
     */
    public function __construct(
        public array $names,
        public array $companies,
        public ?array $tags = null,
        public ?array $counts = null,
        public ?array $more = null,
        public ?array $flags = null,
    ) {}
}

class SchemaFoundedCompany
{
    public function __construct(public string $name, public ?int $founded) {}
}

class SchemaNullables
{
    /**
     * @param  list<string>|null  $tags
     */
    public function __construct(
        #[Description('Anything else')] public ?string $notes,
        #[Constraints(minimum: 18)] public ?int $age,
        public ?SchemaPlan $plan = null,
        public ?SchemaPriority $priority = null,
        public ?SchemaFoundedCompany $company = null,
        public ?array $tags = null,
        public ?DateTimeImmutable $contacted_at = null,
        #[Constraints(pattern: '^https')] public ?string $site = null,
        public ?int $seats = 5,
    ) {}
}

class SchemaSixNullables
{
    public function __construct(
        public ?string $a = null,
        public ?string $b = null,
        public ?string $c = null,
        public ?string $d = null,
        public ?string $e = null,
        public ?string $f = null,
    ) {}
}

class SchemaManyNullables
{
    public function __construct(public SchemaSixNullables $first, public SchemaSixNullables $second, public SchemaSixNullables $third) {}
}
