<?php

declare(strict_types=1);

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\ToolError;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Schema\Attributes\Description;

// The tools the tool tests define: the define tools page's examples (get_weather, get_stock_price), and composed
// ones beside them (get_time, get_forecast, the description order, the screenshot toolset's handler).

enum WeatherUnit: string
{
    case Celsius = 'celsius';
    case Fahrenheit = 'fahrenheit';
}

#[Description('Get the current weather in a given location')]
class GetWeather
{
    public ?WeatherUnit $lastUnit = null;

    public function __invoke(
        #[Description('The city and state, e.g. San Francisco, CA')] string $location,
        #[Description("The unit of temperature, either 'celsius' or 'fahrenheit'")] ?WeatherUnit $unit = null,
    ): string {
        $this->lastUnit = $unit;

        return '15 degrees';
    }
}

/**
 * Retrieves the current stock price for a given ticker symbol. The ticker symbol must be a valid symbol for a publicly
 * traded company on a major US stock exchange like NYSE or NASDAQ. The tool will return the latest trade price in USD.
 *
 * It should be used when the user asks about the current or most recent price of a specific stock. It will not
 * provide any other information about the stock or company.
 *
 * @internal
 */
class GetStockPrice
{
    public function __invoke(string $ticker): string
    {
        return $ticker;
    }
}

class GetTime
{
    /**
     * Get the current time in a given time zone
     */
    public function __invoke(): string
    {
        return '15 degrees';
    }
}

/**
 * Class GetForecast
 */
class GetForecast
{
    #[Description('Get the daily forecast for a location')]
    public function __invoke(string $location): string
    {
        return $location;
    }
}

/**
 * The class's docblock.
 */
#[Description('The class attribute')]
class DescribedTwice
{
    /**
     * The method's docblock.
     */
    #[Description('The method attribute')]
    public function __invoke(): string
    {
        return '';
    }
}

/**
 * The class's docblock.
 */
class DocumentedTwice
{
    /**
     * The method's docblock.
     */
    public function __invoke(): string
    {
        return '';
    }
}

abstract class AbstractWeather
{
    abstract public function __invoke(string $location): string;
}

class NotATool {}

/**
 * A handler with no name, as a computer toolset's is: it tells its calls apart by their toolset_name.
 */
class ScreenshotToolset implements ToolContract
{
    public function __construct(private readonly bool $refuses = false) {}

    public function toArray(): array
    {
        return ['type' => 'computer_toolset_20260801'];
    }

    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;

        return ($block['toolset_name'] ?? null) === 'computer';
    }

    public function result(CreateResponseContent|array $toolUse): array
    {
        if ($this->refuses) {
            throw new ToolError('The screen is locked.');
        }

        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;

        return ['type' => 'tool_result', 'tool_use_id' => $block['id'] ?? '', 'toolset_name' => 'computer', 'content' => 'A screenshot.'];
    }
}

class ToolCountingBuilds
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function __invoke(string $location): string
    {
        return $location;
    }
}
