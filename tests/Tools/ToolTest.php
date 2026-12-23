<?php

declare(strict_types=1);

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Schema\Attributes\Constraints;
use Anthropic\Schema\Attributes\Description;
use Anthropic\Testing\Blocks;
use Anthropic\Tools\Tool;
use Anthropic\Tools\ToolCall;
use Anthropic\Tools\ToolRunning;
use Anthropic\Tools\WaitTool;

/**
 * The tool use pages' response calling get_weather: the define tools page's input, or the handle tool calls page's
 * with its unit.
 */
function weatherCall(array $input = ['location' => 'San Francisco, CA']): CreateResponse
{
    return CreateResponse::fake([
        'stop_reason' => 'tool_use',
        'content' => [
            Blocks::text("I'll check the current weather in San Francisco for you."),
            Blocks::toolUse('get_weather', $input, 'toolu_01A09q90qw90lq917835lq9'),
        ],
    ]);
}

test('a class becomes the definition the docs show', function () {
    expect(Tool::fromClass(GetWeather::class)->toArray())->toBe([
        'name' => 'get_weather',
        'description' => 'Get the current weather in a given location',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'location' => ['type' => 'string', 'description' => 'The city and state, e.g. San Francisco, CA'],
                'unit' => ['type' => 'string', 'enum' => ['celsius', 'fahrenheit'], 'description' => "The unit of temperature, either 'celsius' or 'fahrenheit'"],
            ],
            'required' => ['location'],
            'additionalProperties' => false,
        ],
    ]);
});

test('a closure becomes a tool, its options going in the definition as they are', function () {
    $examples = [['location' => 'San Francisco, CA', 'unit' => 'fahrenheit'], ['location' => 'Tokyo, Japan', 'unit' => 'celsius'], ['location' => 'New York, NY']];
    $tool = Tool::make('get_weather', #[Description('Get the current weather in a given location')] fn (string $location): string => '15 degrees', options: [
        'input_examples' => $examples,
        'cache_control' => ['type' => 'ephemeral'],
    ]);

    expect($tool->toArray())->toBe([
        'name' => 'get_weather',
        'description' => 'Get the current weather in a given location',
        'input_schema' => ['type' => 'object', 'properties' => ['location' => ['type' => 'string']], 'required' => ['location'], 'additionalProperties' => false],
        'input_examples' => $examples,
        'cache_control' => ['type' => 'ephemeral'],
    ]);
});

test('the description comes from an attribute, else the docblock, the class one first', function () {
    // composed: the page's good description, in two paragraphs
    expect(Tool::fromClass(GetStockPrice::class)->description)->toBe("Retrieves the current stock price for a given ticker symbol. The ticker symbol must be a valid symbol for a publicly traded company on a major US stock exchange like NYSE or NASDAQ. The tool will return the latest trade price in USD.\n\nIt should be used when the user asks about the current or most recent price of a specific stock. It will not provide any other information about the stock or company.")
        // composed: a forecast tool beside the page's weather one
        ->and(Tool::fromClass(GetForecast::class)->description)->toBe('Get the daily forecast for a location')
        ->and(Tool::fromClass(DescribedTwice::class)->description)->toBe('The class attribute')
        ->and(Tool::fromClass(DocumentedTwice::class)->description)->toBe("The class's docblock.")
        ->and(Tool::fromClass(GetTime::class)->description)->toBe('Get the current time in a given time zone')
        ->and(Tool::fromClass(GetTime::class, description: 'Gets the time.')->description)->toBe('Gets the time.')
        ->and(Tool::make('get_time', fn (): string => '')->toArray())->not->toHaveKey('description');
});

test('a strict tool sends its schema sanitized, and keeps the constraints it checks', function () {
    $handler = fn (#[Constraints(minimum: 1, maximum: 5)] int $days): string => '';

    // composed: the forecast length the docs' weather tool could take
    expect(Tool::make('get_forecast', $handler, options: ['strict' => true])->toArray()['input_schema']['properties']['days'])->toBe(['type' => 'integer', 'description' => '{minimum: 1, maximum: 5}'])
        ->and(Tool::make('get_forecast', $handler)->toArray()['input_schema']['properties']['days'])->toBe(['type' => 'integer', 'minimum' => 1, 'maximum' => 5])
        ->and(Tool::make('get_forecast', $handler, options: ['strict' => true])->result(Blocks::toolUse('get_forecast', ['days' => 9]))['is_error'])->toBeTrue();
});

test('a tool without parameters sends properties as an object', function () {
    expect(json_encode(Tool::fromClass(GetTime::class)->toArray()['input_schema']))->toBe('{"type":"object","properties":{},"required":[],"additionalProperties":false}');
});

test('what the API would refuse fails as the tool is built', function (Closure $build, string $message) {
    expect($build)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a space in the name' => [fn () => Tool::make('get weather', fn (): string => ''), 'tool name'],
    'a name too long' => [fn () => Tool::make(str_repeat('a', 129), fn (): string => ''), 'tool name'],
    'a newline after the name' => [fn () => Tool::make("get_weather\n", fn (): string => ''), 'tool name'],
    'a class without __invoke' => [fn () => Tool::fromClass(NotATool::class), '__invoke'],
    'a closure through fromClass()' => [fn () => Tool::fromClass(fn (string $location): string => ''), 'Tool::make'],
    'an anonymous class without a name' => [fn () => Tool::fromClass(new class
    {
        public function __invoke(): string
        {
            return '';
        }
    }), 'anonymous'],
    'the description as an option' => [fn () => Tool::make('get_weather', fn (): string => '', options: ['description' => 'Get the current weather in a given location']), 'argument of its own'],
    'the name as an option' => [fn () => Tool::fromClass(GetWeather::class, options: ['name' => 'get_weather']), 'argument of its own'],
    'an input_schema that is no array' => [fn () => Tool::make('get_weather', fn (array $input): string => '', options: ['input_schema' => new ArrayObject]), 'object schema'],
    'an input_schema of no object' => [fn () => Tool::make('get_weather', fn (array $input): string => '', options: ['input_schema' => []]), 'object schema'],
    'an abstract class without an instance' => [fn () => Tool::fromClass(AbstractWeather::class), 'instance:'],
    'an instance without __invoke' => [fn () => Tool::fromClass(GetWeather::class, instance: new NotATool), 'needs an __invoke() method to run'],
    'an instance naming a parameter otherwise' => [fn () => Tool::fromClass(GetWeather::class, instance: new class
    {
        public function __invoke(string $city): string
        {
            return $city;
        }
    }), 'parameter names'],
]);

test('result() runs the tool on the call and answers it, its input built as the parameters say', function () {
    $weather = new GetWeather;

    expect(Tool::fromClass($weather)->result(weatherCall(['location' => 'San Francisco, CA', 'unit' => 'celsius'])->content[1]))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', 'content' => '15 degrees'])
        ->and($weather->lastUnit)->toBe(WeatherUnit::Celsius);
});

test('a ToolError answers with is_error and its content', function () {
    $tool = Tool::make('get_weather', fn (string $location): string => throw new ToolError('ConnectionError: the weather service API is not available (HTTP 500)'));

    expect($tool->result(weatherCall()->content[1]))->toBe([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
        'content' => 'ConnectionError: the weather service API is not available (HTTP 500)',
        'is_error' => true,
    ]);
});

test('an input the schema rejects answers with is_error and what is wrong, so Claude can call again', function () {
    // composed: the page's call without its required location
    expect(Tool::fromClass(GetWeather::class)->result(weatherCall(['unit' => 'celsius'])->content[1]))->toBe([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
        'content' => "Invalid input:\n- \$.location: is required",
        'is_error' => true,
    ]);
});

test('any other exception is thrown, not sent to Claude', function () {
    $tool = Tool::make('get_weather', fn (string $location): string => throw new RuntimeException('the weather service key is wrong'));

    expect(fn () => $tool->result(weatherCall()->content[1]))->toThrow(RuntimeException::class, 'the weather service key is wrong');
});

test('what a tool returns becomes the content', function (mixed $returned, array $result) {
    $tool = Tool::make('get_weather', fn (string $location): mixed => $returned);

    expect($tool->result(weatherCall()->content[1]))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9', ...$result]);
})->with([
    'nothing, an empty result' => [null, []],
    'content blocks' => [
        [['type' => 'text', 'text' => '15 degrees'], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => '/9j/4AAQSkZJRg']]],
        ['content' => [['type' => 'text', 'text' => '15 degrees'], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => '/9j/4AAQSkZJRg']]]],
    ],
    // composed: the page's reading as data
    'anything else, as its JSON' => [['temperature' => 15, 'unit' => 'celsius'], ['content' => '{"temperature":15,"unit":"celsius"}']],
]);

test('a ToolError of one block answers with it in a list, and content the API would refuse with the message', function () {
    $block = ['type' => 'text', 'text' => 'Rate limit exceeded. Retry after 60 seconds.'];

    expect(Tool::make('get_weather', fn (string $location): string => throw new ToolError($block))->result(weatherCall()->content[1])['content'])->toBe([$block])
        ->and(Tool::make('get_weather', fn (string $location): string => throw new ToolError(['Rate limit exceeded.']))->result(weatherCall()->content[1])['content'])->toBe('[unknown]');
});

test('a ToolError of content blocks answers with them, its message their text', function () {
    $error = new ToolError([['type' => 'text', 'text' => 'Rate limit exceeded. Retry after 60 seconds.'], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => '/9j/4AAQSkZJRg']]]);

    expect($error->getMessage())->toBe('Rate limit exceeded. Retry after 60 seconds. [image]')
        ->and(Tool::make('get_weather', fn (string $location): string => throw $error)->result(weatherCall()->content[1])['content'])->toBe($error->content);
});

test('an input_schema of your own goes as it is, and the handler gets the input as an array', function () {
    $schema = ['type' => 'object', 'properties' => ['location' => ['type' => 'string']], 'required' => ['location']];
    $tool = Tool::make('get_weather', fn (array $input): string => $input['location'], options: ['input_schema' => $schema]);

    expect($tool->toArray()['input_schema'])->toBe($schema)
        ->and($tool->result(weatherCall()->content[1])['content'])->toBe('San Francisco, CA');
});

test('a strict tool sends an input_schema of your own sanitized, and checks the input against it as written', function () {
    // composed: the docs' location with a refused keyword
    $schema = ['type' => 'object', 'properties' => ['location' => ['type' => 'string', 'minLength' => 20]], 'required' => ['location']];
    $tool = Tool::make('get_weather', fn (array $input): string => '', options: ['input_schema' => $schema, 'strict' => true]);

    expect($tool->toArray()['input_schema']['properties']['location'])->toBe(['type' => 'string', 'description' => '{minLength: 20}'])
        ->and($tool->result(weatherCall()->content[1])['content'])->toBe('Invalid input:
- $.location: should be at least 20 characters');
});

test('an input that is no object answers with is_error', function () {
    expect(Tool::fromClass(GetTime::class)->result(['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_time', 'input' => 'San Francisco, CA']))->toBe([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_01A09q90qw90lq917835lq9',
        'content' => "Invalid input:\n- \$: should be object, string given",
        'is_error' => true,
    ])->and(Tool::fromClass(GetTime::class)->result(['type' => 'tool_use', 'id' => 'toolu_01A09q90qw90lq917835lq9', 'name' => 'get_time', 'input' => new ArrayObject])['content'])->toBe('15 degrees');
});

test('a call builds lists and enums in any case, and a Stringable return is its text', function () {
    $weather = new GetWeather;
    $cities = Tool::make(
        'get_weather',
        /** @param list<string> $locations */
        fn (array $locations): Stringable => new class(implode(' and ', $locations)) implements Stringable
        {
            public function __construct(private readonly string $text) {}

            public function __toString(): string
            {
                return $this->text;
            }
        },
    );

    // composed: the page's call, its unit in another case, and two of its example locations
    expect(Tool::fromClass($weather)->result(weatherCall(['location' => 'San Francisco, CA', 'unit' => 'Celsius'])->content[1])['content'])->toBe('15 degrees')
        ->and($weather->lastUnit)->toBe(WeatherUnit::Celsius)
        ->and($cities->toArray()['input_schema']['properties'])->toBe(['locations' => ['type' => 'array', 'items' => ['type' => 'string']]])
        ->and($cities->result(Blocks::toolUse('get_weather', ['locations' => ['San Francisco, CA', 'Tokyo, Japan']]))['content'])->toBe('San Francisco, CA and Tokyo, Japan');
});

test('a docblock loses its inline tags and keeps its list items on their own lines', function () {
    $tool = Tool::make(
        'get_weather',
        /**
         * Get the current weather in a given location, as {@see GetWeather} does.
         * Use it for:
         * - the temperature
         * - the conditions
         *
         * @see GetWeather
         */
        fn (string $location): string => '15 degrees',
    );

    // composed: the page's description with a list
    expect($tool->description)->toBe("Get the current weather in a given location, as GetWeather does. Use it for:\n- the temperature\n- the conditions");

    $empty = Tool::make(
        'get_weather',
        /**
         * Get the current weather {@inheritDoc} in a given location, in the unit {@see
         * WeatherUnit} names.
         */
        fn (string $location): string => '15 degrees',
    );

    // composed: a tag without text leaves one space, and one that wraps keeps its text
    expect($empty->description)->toBe('Get the current weather in a given location, in the unit WeatherUnit names.');
});

test('a definition the API would refuse throws before the class is built', function (array $arguments, string $message) {
    ToolCountingBuilds::$built = 0;

    expect(fn () => Tool::fromClass(ToolCountingBuilds::class, ...$arguments))->toThrow(InvalidArgumentException::class, $message)
        ->and(ToolCountingBuilds::$built)->toBe(0)
        ->and(Tool::fromClass(ToolCountingBuilds::class)->call(['location' => 'Paris']))->toBe('Paris')
        ->and(ToolCountingBuilds::$built)->toBe(1);
})->with([
    'a bad name' => [['name' => 'get weather'], "isn't a tool name"],
    'a name among the options' => [['options' => ['name' => 'get_weather']], 'an argument of its own'],
    'an input_schema that is no object' => [['options' => ['input_schema' => []]], 'is an object schema'],
]);

test('handles() matches a call by name, never a toolset member of the same name', function () {
    $tool = Tool::fromClass(GetWeather::class);

    expect($tool->handles(weatherCall()->content[1]))->toBeTrue()
        ->and($tool->handles(weatherCall()->content[0]))->toBeFalse()
        // composed: a browser toolset member named like the tool
        ->and($tool->handles([...Blocks::toolUse('get_weather'), 'toolset_name' => 'browser']))->toBeFalse()
        ->and(Tool::make('screenshot', fn (): ?string => null)->result([...Blocks::toolUse('screenshot'), 'toolset_name' => 'computer']))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_01T1x1fJ34qAmk2tNTrN7Up6', 'toolset_name' => 'computer']);
});

test('an instance runs the calls while the definition stays the class asked for', function () {
    $double = new class extends GetWeather
    {
        public function __invoke(string $location, ?WeatherUnit $unit = null): string
        {
            return "15 degrees in {$location}";
        }
    };

    $tool = Tool::fromClass(GetWeather::class, instance: $double);

    expect($tool->toArray())->toBe(Tool::fromClass(GetWeather::class)->toArray())
        ->and($tool->result(weatherCall()->content[1])['content'])->toBe('15 degrees in San Francisco, CA');
});

test('an input_schema of your own goes out with {} wherever it takes an object, nested too', function () {
    // composed: a schema decoded from JSON, its empty objects arrays now
    $schema = json_decode('{"type":"object","properties":{"filters":{"type":"object","properties":{}}}}', true);

    expect(json_encode(Tool::make('search', fn (array $input): string => 'none', options: ['input_schema' => $schema])->toArray()['input_schema']))
        ->toBe('{"type":"object","properties":{"filters":{"type":"object","properties":{}}}}');
});

test('a tool that answers with ToolRunning gives a running result, which can also carry blocks', function () {
    $tool = Tool::make('run_tests', fn (string $package): ToolRunning => new ToolRunning("Started the tests of {$package}. They are still running."));
    $blocks = Tool::make('run_tests', fn (): ToolRunning => new ToolRunning([says('Started job 12. The tests are still running.')]));

    expect($tool->result(runsTests()))->toBe(stillRuns())
        ->and($blocks->result(['input' => []] + runsTests()))->toBe(['type' => 'tool_result', 'tool_use_id' => 'toolu_api', 'content' => [says('Started job 12. The tests are still running.')], 'status' => 'running']);
});

test('a handler gets the call it answers through a ToolCall parameter, which its schema leaves out', function () {
    $handled = null;
    $tool = Tool::make('run_tests', function (ToolCall $call, string $package) use (&$handled): string {
        $handled = $call;

        return $package;
    });
    $result = $tool->result(CreateResponse::fake(['content' => [runsTests()]])->content[0]);

    expect($tool->inputSchema)->toBe(['type' => 'object', 'properties' => ['package' => ['type' => 'string']], 'required' => ['package'], 'additionalProperties' => false])
        ->and($result)->toBe(resultOf('toolu_api', 'api'))
        ->and($handled)->toEqual(new ToolCall('toolu_api', 'run_tests', ['package' => 'api']))
        // Claude can't fill the parameter in
        ->and($tool->result(['input' => ['package' => 'api', 'call' => 'x']] + runsTests()))->toHaveKey('is_error', true)
        ->and(fn () => $tool->call(['package' => 'api']))->toThrow(InvalidArgumentException::class, "The [run_tests] tool's handler takes the call it answers");
});

test('a handler with an input_schema of its own gets the call too, on either side of the input', function (Closure $handler) {
    $tool = Tool::make('run_tests', $handler, options: ['input_schema' => ['type' => 'object', 'properties' => ['package' => ['type' => 'string']]]]);

    expect($tool->result(runsTests()))->toBe(resultOf('toolu_api', 'toolu_api: api'));
})->with([
    'after it' => [fn (array $input, ToolCall $call): string => "{$call->id}: {$input['package']}"],
    'before it' => [fn (ToolCall $call, array $input): string => "{$call->id}: {$input['package']}"],
    'past another parameter' => [fn (array $input, bool $quick = false, ?ToolCall $call = null): string => "{$call?->id}: {$input['package']}"],
]);

test('an invokable class gets the call, its instance included', function () {
    $tool = Tool::fromClass(new class
    {
        public function __invoke(string $package, ToolCall $call): ToolRunning
        {
            return new ToolRunning("{$call->name} {$call->id}: {$package}");
        }
    }, name: 'run_tests');

    expect($tool->result(runsTests())['content'])->toBe('run_tests toolu_api: api');
});

test('the wait tool is the docs\' definition, with its limit and its cache breakpoint', function () {
    $wait = new WaitTool(600, options: ['cache_control' => ['type' => 'ephemeral']]);

    expect((new WaitTool)->toArray())->toBe(['type' => 'wait_20261101', 'name' => 'wait'])
        ->and($wait->toArray())->toBe(['type' => 'wait_20261101', 'name' => 'wait', 'max_wait_seconds' => 600, 'cache_control' => ['type' => 'ephemeral']])
        ->and($wait->handles(waits()))->toBeTrue()
        ->and($wait->handles(runsTests()))->toBeFalse()
        ->and($wait->handles(['toolset_name' => 'browser'] + waits()))->toBeFalse()
        // only a thread or a runner knows what still runs
        ->and(fn () => $wait->result(waits()))->toThrow(LogicException::class, 'answers its calls')
        ->and(fn () => new WaitTool(options: ['max_wait_seconds' => 600]))->toThrow(InvalidArgumentException::class, 'maxSeconds');
});

test('a tool is defined for an agent too, without what an agent\'s tool refuses', function () {
    $tool = Tool::make('find_order', fn (string $number, ?string $email = null): string => $number, 'Finds an order by its number.', ['strict' => true, 'cache_control' => ['type' => 'ephemeral']]);

    // the live API refuses `strict` and `cache_control`, an unknown field each
    expect($tool->toAgentTool())->toBe([
        'type' => 'custom',
        'name' => 'find_order',
        'description' => 'Finds an order by its number.',
        'input_schema' => $tool->inputSchema,
    ])
        ->and($tool->toAgentTool('always_ask')['permission_policy'])->toBe(['type' => 'always_ask'])
        // a tool without parameters, whose `properties` the API refuses as a list
        ->and(json_encode(Tool::make('get_time', fn (): string => '10:42', 'Gives the time.')->toAgentTool()['input_schema']))->toContain('"properties":{}');
});

test('a tool an agent can\'t have says why', function () {
    $schema = ['type' => 'object', 'properties' => ['item' => ['anyOf' => [['$ref' => '#/$defs/item']]]], '$defs' => ['item' => ['type' => 'string']]];

    expect(fn () => Tool::make('get_time', fn (): string => '10:42')->toAgentTool())->toThrow(InvalidArgumentException::class, 'needs a description')
        ->and(fn () => Tool::make('get_time', fn (): string => '10:42', ' ')->toAgentTool())->toThrow(InvalidArgumentException::class, 'needs a description')
        ->and(fn () => Tool::make('buy', fn (array $input): string => 'ok', 'Buys it.', ['input_schema' => $schema])->toAgentTool())->toThrow(InvalidArgumentException::class, 'has a $ref')
        // a property of that name refers to nothing
        ->and(Tool::make('buy', fn (array $input): string => 'ok', 'Buys it.', ['input_schema' => ['type' => 'object', 'properties' => ['$ref' => ['type' => 'string']]]])->toAgentTool())->toHaveKey('type', 'custom');
});
