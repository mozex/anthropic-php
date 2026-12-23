<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Schema\Schema;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\Tool;

test('a class becomes the schema the structured outputs page shows', function () {
    expect(Schema::of(SchemaContact::class))->toBe([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'email' => ['type' => 'string'],
            'plan_interest' => ['type' => 'string'],
            'demo_requested' => ['type' => 'boolean'],
        ],
        'required' => ['name', 'email', 'plan_interest', 'demo_requested'],
        'additionalProperties' => false,
    ]);
});

test('a nullable property is asked for, null allowed, and one with a default of its own is optional', function () {
    // the later models page: "keep the property required and allow null"
    $sent = Schema::format(SchemaNullables::class)['schema'];

    expect($sent['required'])->toBe(['notes', 'age', 'plan', 'priority', 'company', 'tags', 'contacted_at', 'site'])
        ->and($sent['properties']['notes'])->toBe(['type' => ['string', 'null'], 'description' => 'Anything else'])
        ->and($sent['properties']['age'])->toBe(['type' => ['integer', 'null'], 'description' => '{minimum: 18}'])
        // the API refuses an enum beside a list of types
        ->and($sent['properties']['plan'])->toBe(['enum' => ['free', 'Enterprise', null]])
        ->and($sent['properties']['priority'])->toBe(['enum' => [1, 2, null]])
        ->and($sent['properties']['company'])->toBe(['type' => ['object', 'null'], 'properties' => ['name' => ['type' => 'string'], 'founded' => ['type' => ['integer', 'null']]], 'required' => ['name', 'founded'], 'additionalProperties' => false])
        ->and($sent['properties']['tags'])->toBe(['type' => ['array', 'null'], 'items' => ['type' => 'string']])
        ->and($sent['properties']['contacted_at'])->toBe(['type' => ['string', 'null'], 'format' => 'date-time'])
        ->and($sent['properties']['seats'])->toBe(['type' => 'integer', 'default' => 5]);
});

test('a nullable property of a reply can be null or missing, at any depth', function (array $reply) {
    $built = CreateResponse::fake(['content' => [Blocks::text(json_encode($reply))]])->parse(SchemaNullables::class);

    expect($built->notes)->toBeNull()
        ->and($built->plan)->toBeNull()
        ->and($built->seats)->toBe(5)
        ->and($built->company?->founded)->toBeNull()
        ->and(Schema::errors($reply, SchemaNullables::class))->toBe([])
        // the array of(), which parse() takes too
        ->and(Schema::errors($reply, Schema::of(SchemaNullables::class)))->toBe([]);
})->with([
    'null' => [['notes' => null, 'age' => null, 'plan' => null, 'priority' => null, 'company' => ['name' => 'Acme', 'founded' => null], 'tags' => null, 'contacted_at' => null, 'site' => null]],
    'a null class' => [['notes' => null, 'company' => null]],
    'missing, as a reply made before could be' => [['company' => ['name' => 'Acme']]],
]);

test('a class with more nullable properties than the API takes keeps them all optional', function () {
    // three of six, nested: the API takes 18 optional ones there, and 16 that allow null
    $schema = Schema::format(SchemaManyNullables::class)['schema'];

    expect($schema['properties']['first'])->toBe(['type' => 'object', 'properties' => array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], ['type' => 'string']), 'required' => [], 'additionalProperties' => false])
        ->and($schema['required'])->toBe(['first', 'second', 'third'])
        ->and(Schema::of(SchemaManyNullables::class)['properties']['third']['properties']['f'])->toBe(['type' => 'string']);
});

test('a tool\'s nullable arguments stay optional, those of a class it takes too', function () {
    $schema = Tool::make('book', fn (SchemaNullables $contact, ?string $note = null): string => '')->toArray()['input_schema'];

    expect($schema['required'])->toBe(['contact'])
        ->and($schema['properties']['note'])->toBe(['type' => 'string'])
        ->and($schema['properties']['contact']['required'])->toBe([])
        ->and($schema['properties']['contact']['properties']['age'])->toBe(['type' => 'integer', 'minimum' => 18]);
});

test('sanitize() moves what isn\'t JSON Schema\'s into the description, in a strict tool\'s schema too', function () {
    // the later models page: OpenAPI's `nullable` and a custom `x-order`; a property can have a keyword's name
    $schema = ['type' => 'object', 'properties' => [
        'name' => ['type' => 'string', 'description' => 'The name', 'x-order' => 1, 'nullable' => true, 'examples' => ['Ann']],
        'x-order' => ['type' => 'integer', 'example' => 3],
        'plan' => ['type' => ['string', 'null'], 'enum' => ['free', null]],
        'kind' => ['type' => ['string'], 'const' => 'lead'],
        'point' => ['type' => 'array', 'items' => [['type' => 'number', 'minimum' => 0], ['type' => 'number']]],
    ]];
    $sent = [
        'name' => ['type' => 'string', 'description' => "The name\n\n{x-order: 1, nullable: true}", 'examples' => ['Ann']],
        'x-order' => ['type' => 'integer', 'description' => '{example: 3}'],
        'plan' => ['enum' => ['free', null]],
        'kind' => ['const' => 'lead'],
        // a tuple's positions are no keywords
        'point' => ['type' => 'array', 'items' => [['type' => 'number', 'description' => '{minimum: 0}'], ['type' => 'number']]],
    ];

    expect(Schema::sanitize($schema)['properties'])->toBe($sent)
        ->and(Tool::make('save', fn (array $input): string => '', options: ['strict' => true, 'input_schema' => $schema])->toArray()['input_schema']['properties'])->toBe($sent);
});

test('enums, nested classes, lists, dates, descriptions, constraints and defaults become their schema', function () {
    $schema = Schema::of(SchemaLead::class);

    expect($schema['description'])->toBe('A lead from an email')
        ->and($schema['properties']['name'])->toBe(['type' => 'string', 'description' => 'Their full name'])
        ->and($schema['properties']['email'])->toBe(['type' => 'string', 'format' => 'email'])
        ->and($schema['properties']['plan'])->toBe(['type' => 'string', 'enum' => ['free', 'Enterprise']])
        ->and($schema['properties']['priority'])->toBe(['type' => 'integer', 'enum' => [1, 2]])
        ->and($schema['properties']['company']['properties'])->toBe(['name' => ['type' => 'string']])
        ->and($schema['properties']['previous']['items']['type'])->toBe('object')
        ->and($schema['properties']['tags'])->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($schema['properties']['contacted_at'])->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and($schema['properties']['seats'])->toBe(['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 1])
        ->and($schema['properties']['score'])->toBe(['type' => 'number', 'default' => 0.0])
        ->and($schema['required'])->toBe(['name', 'email', 'plan', 'priority', 'company', 'previous', 'tags', 'contacted_at']);
});

test('the API gets the schema sanitized: its refused keywords in the description, every object closed', function () {
    $format = Schema::format(SchemaLead::class);

    expect($format['type'])->toBe('json_schema')
        // the docs' example: "a field with minimum: 100 ... adds {minimum: 100} to the field's description"
        ->and($format['schema']['properties']['seats'])->toBe(['type' => 'integer', 'default' => 1, 'description' => '{minimum: 1, maximum: 500}'])
        ->and($format['schema']['properties']['company']['additionalProperties'])->toBeFalse()
        ->and($format['schema']['properties']['previous']['items']['additionalProperties'])->toBeFalse();
});

test('sanitize() handles any schema, every object at every depth, and leaves what the API takes', function () {
    // composed: a schema with each keyword the page lists as refused, beside ones it takes
    $schema = Schema::sanitize([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'description' => 'The name', 'minLength' => 1, 'maxLength' => 50, 'pattern' => '^[A-Z]'],
            'site' => ['type' => 'string', 'format' => 'url'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]], 'minItems' => 1, 'maxItems' => 5],
            'more' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2],
            'either' => ['anyOf' => [['type' => 'object', 'properties' => []], ['type' => 'null']]],
            'ref' => ['$ref' => '#/$defs/Item'],
        ],
        '$defs' => ['Item' => ['type' => 'object', 'properties' => ['n' => ['type' => 'number', 'multipleOf' => 0.5]]]],
        'additionalProperties' => true,
    ]);

    expect($schema['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['name'])->toBe(['type' => 'string', 'description' => "The name\n\n{minLength: 1, maxLength: 50}", 'pattern' => '^[A-Z]'])
        ->and($schema['properties']['site'])->toBe(['type' => 'string', 'description' => '{format: "url"}'])
        ->and($schema['properties']['tags']['minItems'])->toBe(1)
        ->and($schema['properties']['tags']['description'])->toBe('{maxItems: 5}')
        ->and($schema['properties']['tags']['items']['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['more']['description'])->toBe('{minItems: 2}')
        ->and($schema['properties']['either']['anyOf'][0]['additionalProperties'])->toBeFalse()
        ->and($schema['$defs']['Item']['additionalProperties'])->toBeFalse()
        ->and($schema['$defs']['Item']['properties']['n'])->toBe(['type' => 'number', 'description' => '{multipleOf: 0.5}']);
});

test('a schema of your own goes to the API as it is', function () {
    $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer', 'minimum' => 3]]];

    expect(Schema::format($schema))->toBe(['type' => 'json_schema', 'schema' => $schema]);
});

test('a class the API could not take fails before anything is sent', function (string $class, string $message) {
    expect(fn () => Schema::of($class))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'recursion' => [SchemaRecursive::class, 'holds itself'],
    'no constructor' => [stdClass::class, 'needs constructor parameters'],
    'a pure enum' => [(new class(SchemaPure::One)
    {
        public function __construct(public SchemaPure $pure) {}
    })::class, 'pure enum'],
    'no type' => [(new class('x')
    {
        public function __construct(public mixed $anything) {}
    })::class, 'needs one type'],
    'an untyped array' => [(new class([])
    {
        public function __construct(public array $things) {}
    })::class, '#[ListOf'],
    'a variadic parameter' => [(new class
    {
        public function __construct(string ...$names) {}
    })::class, 'is variadic'],
    'an abstract class' => [SchemaAbstract::class, "can't be built"],
    'an abstract date' => [(new class
    {
        public function __construct(public ?SchemaAbstractMoment $at = null) {}
    })::class, "a reply can't be built as"],
]);

test('a date interface other than DateTimeInterface fails before anything is sent', function () {
    $class = new class
    {
        public function __construct(public ?SchemaMomentInterface $at = null) {}
    };

    expect(fn () => Schema::of($class::class))->toThrow(InvalidArgumentException::class, "a reply can't be built as");
});

test('a date typed in lowercase, as PHP allows, is still a date', function () {
    // eval() keeps the case, which the code style would fix
    $typed = eval('return new class(new DateTimeImmutable) { public function __construct(public datetimeinterface $at) {} };');
    $class = $typed::class;

    expect(Schema::of($class)['properties']['at'])->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and(Schema::hydrate($class, ['at' => '2026-01-02T10:00:00Z'])->at)->toBeInstanceOf(DateTimeImmutable::class);
});

test('a list typed by a nullable or non-empty @param is still a list', function () {
    $properties = Schema::of(SchemaTagged::class)['properties'];

    expect($properties['names']['items'])->toBe(['type' => 'string'])
        ->and($properties['companies']['items']['type'])->toBe('object')
        ->and($properties['tags']['items'])->toBe(['type' => 'string'])
        ->and($properties['counts']['items'])->toBe(['type' => 'integer'])
        ->and($properties['more']['items']['type'])->toBe('object')
        ->and($properties['flags']['items'])->toBe(['type' => 'boolean']);
});

test('a reply is checked against every constraint of the schema as written', function () {
    // composed: the page's contact, with a value breaking each constraint of the lead
    $errors = Schema::errors([
        'name' => 'john',
        'email' => 'not an email',
        'plan' => 'free',
        'priority' => 3,
        'company' => ['name' => 'Acme', 'extra' => true],
        'previous' => [['name' => 1]],
        'tags' => ['a'],
        'contacted_at' => '2026-10-31T09:00:00Z',
        'seats' => 900,
    ], SchemaLead::class);

    expect($errors)->toBe([
        '$.email: should be a email',
        '$.priority: should be one of [1,2]',
        '$.company.extra: isn\'t a property of the schema',
        '$.previous[0].name: should be string, int given',
        '$.seats: should be at most 500',
    ]);
});

test('a string enum matches whatever its case, as the page says Claude can change it', function () {
    expect(Schema::errors(['plan' => 'enterprise'], ['type' => 'object', 'properties' => ['plan' => ['type' => 'string', 'enum' => ['Enterprise']]]]))->toBe([]);
});

test('references, unions and required properties are checked', function () {
    $schema = [
        'type' => 'object',
        'properties' => ['item' => ['$ref' => '#/$defs/Item'], 'maybe' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]]],
        'required' => ['item', 'maybe'],
        '$defs' => ['Item' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer', 'minimum' => 3]], 'required' => ['n']]],
    ];

    expect(Schema::errors(['item' => ['n' => 2], 'maybe' => 4], $schema))->toBe(['$.item.n: should be at least 3', '$.maybe: matches none of the schemas it could be'])
        ->and(Schema::errors(['item' => []], $schema))->toBe(['$.maybe: is required', '$.item.n: is required']);
});

test('a reply becomes the class, its nested classes, enums, dates and lists built', function () {
    // composed: the page's contact, with a value for each other property of the lead
    $lead = Schema::hydrate(SchemaLead::class, [
        'name' => 'John Smith',
        'email' => 'john@example.com',
        'plan' => 'enterprise',
        'priority' => 2,
        'company' => ['name' => 'Acme'],
        'previous' => [['name' => 'Initech']],
        'tags' => ['demo'],
        'contacted_at' => '2026-10-31T09:00:00Z',
        'score' => 4,
    ]);

    expect($lead->plan)->toBe(SchemaPlan::Enterprise)
        ->and($lead->priority)->toBe(SchemaPriority::High)
        ->and($lead->company)->toEqual(new SchemaCompany('Acme'))
        ->and($lead->previous)->toEqual([new SchemaCompany('Initech')])
        ->and($lead->contacted_at->format('Y-m-d'))->toBe('2026-10-31')
        ->and($lead->seats)->toBe(1)
        ->and($lead->score)->toBe(4.0);

    $ordered = Schema::hydrate(SchemaOrderedContact::class, ['name' => 'John Smith', 'email' => 'john@example.com']);

    expect($ordered->notes)->toBeNull()
        ->and($ordered->age)->toBeNull();
});

test('a date is built as the class its parameter names', function () {
    // composed: one date-time for each parameter
    $dates = Schema::hydrate(SchemaDates::class, ['moment' => '2026-10-31T09:00:00Z', 'mutable' => '2026-10-31T09:00:00Z', 'any' => '2026-10-31T09:00:00Z']);

    expect($dates->moment)->toBeInstanceOf(SchemaMoment::class)
        ->and($dates->mutable)->toBeInstanceOf(DateTime::class)
        ->and($dates->any)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($dates->moment->format(DATE_ATOM))->toBe('2026-10-31T09:00:00+00:00');
});

test('an enum value in its own case wins over one in another case', function () {
    expect(Schema::hydrate(SchemaReading::class, ['unit' => 'm'])->unit)->toBe(SchemaUnit::Milli)
        ->and(Schema::hydrate(SchemaReading::class, ['unit' => 'M'])->unit)->toBe(SchemaUnit::Mega);
});

test('a whole-number float builds an int, and one past an int is rejected', function () {
    expect(Schema::hydrate(SchemaOrderedContact::class, ['name' => 'John Smith', 'email' => 'john@example.com', 'age' => 5.0])->age)->toBe(5)
        ->and(Schema::errors(['name' => 'John Smith', 'email' => 'john@example.com', 'age' => 1e20], SchemaOrderedContact::class))->toBe(['$.age: should be integer or null, float given']);
});

test('an int-backed enum sent as a whole float builds its case, alone, in a list or nullable', function () {
    // composed: JSON can write the integer 2 as 2.0, which the schema's integer enum takes
    $priorities = Schema::hydrate(SchemaPriorities::class, ['main' => 2.0, 'others' => [1.0, 2], 'fallback' => 1.0]);

    expect(Schema::errors(['main' => 2.0, 'others' => [1.0, 2], 'fallback' => 1.0], SchemaPriorities::class))->toBe([])
        ->and($priorities->main)->toBe(SchemaPriority::High)
        ->and($priorities->others)->toBe([SchemaPriority::Low, SchemaPriority::High])
        ->and($priorities->fallback)->toBe(SchemaPriority::Low)
        ->and(Schema::errors(['main' => 2.5, 'others' => []], SchemaPriorities::class))->toBe(['$.main: should be integer, float given']);
});

test('each constraint is checked', function (mixed $value, array $schema, array $errors) {
    expect(Schema::errors($value, $schema))->toBe($errors);
})->with([
    // composed: a value on each side of each keyword
    'const, whatever its case' => ['conversation topic', ['const' => 'Conversation Topic'], []],
    'const' => ['other', ['const' => 'Conversation Topic'], ['$: should be "Conversation Topic"']],
    'allOf' => [3, ['allOf' => [['type' => 'integer'], ['minimum' => 5]]], ['$: should be at least 5']],
    'a negative multipleOf' => [-0.3, ['type' => 'number', 'multipleOf' => 0.1], []],
    'multipleOf' => [0.25, ['type' => 'number', 'multipleOf' => 0.1], ['$: should be a multiple of 0.1']],
    'exclusive bounds' => [5, ['type' => 'integer', 'exclusiveMinimum' => 5, 'exclusiveMaximum' => 5], ['$: should be more than 5', '$: should be less than 5']],
    'lengths' => ['ab', ['type' => 'string', 'minLength' => 3], ['$: should be at least 3 characters']],
    'a pattern with a slash' => ['a/b', ['type' => 'string', 'pattern' => '^a/b$'], []],
    'a pattern' => ['a-b', ['type' => 'string', 'pattern' => '^a/b$'], ['$: should match ^a/b$']],
    'uniqueItems' => [['a', 'a'], ['type' => 'array', 'uniqueItems' => true], ['$: should have no item twice']],
    'property counts' => [['a' => 1], ['type' => 'object', 'minProperties' => 2], ['$: should have at least 2 properties']],
    'at most so many properties' => [['a' => 1, 'b' => 2], ['type' => 'object', 'maxProperties' => 1], ['$: should have at most 1 properties']],
    'uniqueItems, whatever the key order' => [[['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]], ['type' => 'array', 'uniqueItems' => true], ['$: should have no item twice']],
    'a large multipleOf' => [PHP_INT_MAX, ['type' => 'integer', 'multipleOf' => 3], PHP_INT_MAX % 3 === 0 ? [] : ['$: should be a multiple of 3']],
    'oneOf' => [5, ['oneOf' => [['type' => 'string'], ['type' => 'null']]], ['$: matches none of the schemas it could be']],
    'an empty object with properties and no type' => [[], ['properties' => ['n' => ['type' => 'integer']], 'required' => ['n']], ['$.n: is required']],
    'a whole float in an integer enum' => [2.0, ['type' => 'integer', 'enum' => [1, 2]], []],
    'an empty object under a type list' => [[], ['type' => ['object', 'null'], 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n']], ['$.n: is required']],
    'an address outside ASCII' => ['jörg@example.com', ['type' => 'string', 'format' => 'email'], []],
    'a URN' => ['urn:isbn:0451450523', ['type' => 'string', 'format' => 'uri'], []],
    'a date-time past the calendar' => ['2026-13-45T25:61:61Z', ['type' => 'string', 'format' => 'date-time'], ['$: should be a date-time']],
    'a date-time past the clock' => ['2026-10-31T24:00:00Z', ['type' => 'string', 'format' => 'date-time'], ['$: should be a date-time']],
    'an offset past the clock' => ['2026-10-31T09:00:00+24:00', ['type' => 'string', 'format' => 'date-time'], ['$: should be a date-time']],
    'a date-time in lower case, with a fraction' => ['2026-10-31t09:00:00.5z', ['type' => 'string', 'format' => 'date-time'], []],
    'a date-time with a space and an offset' => ['2026-10-31 09:00:00+05:30', ['type' => 'string', 'format' => 'date-time'], []],
    'a date and a newline' => ["2026-10-31\n", ['type' => 'string', 'format' => 'date'], ['$: should be a date']],
    'a day past the month' => ['2026-02-30', ['type' => 'string', 'format' => 'date'], ['$: should be a date']],
]);

test('sanitize() drops a oneOf beside an anyOf, as the official SDK does', function () {
    expect(Schema::sanitize(['anyOf' => [['type' => 'integer']], 'oneOf' => [['type' => 'string']]]))->toBe(['anyOf' => [['type' => 'integer']]]);
});

test('a string matches whatever its case, outside ASCII too', function () {
    expect(Schema::errors('über', ['enum' => ['Über']]))->toBe([])
        ->and(Schema::errors('ab', ['type' => 'string', 'maxLength' => 1]))->toBe(['$: should be at most 1 characters'])
        ->and(Schema::errors('ü', ['type' => 'string', 'maxLength' => 1]))->toBe([]);
});

test('sanitize() makes a oneOf an anyOf, each of its schemas sanitized', function () {
    // composed: a union of an object with a refused keyword and null
    $schema = Schema::sanitize(['oneOf' => [['type' => 'object', 'properties' => ['y' => ['type' => 'string', 'minLength' => 2]]], ['type' => 'null']]]);

    expect($schema)->toBe(['anyOf' => [
        ['type' => 'object', 'properties' => ['y' => ['type' => 'string', 'description' => '{minLength: 2}']], 'additionalProperties' => false],
        ['type' => 'null'],
    ]]);
});

test('a value of a schema array comes back with its enum strings in their declared case', function () {
    $schema = [
        'type' => 'object',
        'properties' => [
            'plan' => ['type' => 'string', 'enum' => ['Enterprise Plan', 'Free Plan']],
            'topics' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Topic']],
            'either' => ['anyOf' => [['type' => 'integer'], ['type' => 'string', 'const' => 'Conversation Topic']]],
            'one' => ['oneOf' => [['type' => 'null'], ['type' => 'string', 'enum' => ['Billing']]]],
            'both' => ['allOf' => [['type' => 'string'], ['enum' => ['Sales']]]],
            'count' => ['type' => 'integer'],
        ],
        '$defs' => ['Topic' => ['type' => 'string', 'enum' => ['Billing', 'Sales']]],
    ];

    // composed: the page's warning, "typically in the first letter of a word following a space"
    expect(Schema::hydrate($schema, ['plan' => 'Enterprise plan', 'topics' => ['billing', 'Sales'], 'either' => 'Conversation topic', 'one' => 'billing', 'both' => 'sales', 'count' => 5.0]))
        ->toBe(['plan' => 'Enterprise Plan', 'topics' => ['Billing', 'Sales'], 'either' => 'Conversation Topic', 'one' => 'Billing', 'both' => 'Sales', 'count' => 5]);
});
