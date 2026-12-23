<?php

declare(strict_types=1);

use Anthropic\Exceptions\OverloadedException;
use Anthropic\Middleware\OpenTelemetryMiddleware;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Tool;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

function runnerTracer(InMemoryExporter $exporter): TracerInterface
{
    return (new TracerProvider(new SimpleSpanProcessor($exporter)))->getTracer('test');
}

/**
 * The spans as they ended, by name.
 *
 * @return array<string, ImmutableSpan>
 */
function runnerSpans(InMemoryExporter $exporter): array
{
    $spans = [];

    foreach ($exporter->getSpans() as $span) {
        /** @var ImmutableSpan $span */
        $spans[$span->getName()] = $span;
    }

    return $spans;
}

test('a run is a tool_runner span with each tool call a custom_tool_use span under it, and no tool input or result', function () {
    $exporter = new InMemoryExporter;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $format = ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]];

    // composed: a conversation ID of the application's own
    $fake->messages()->toolRunner([...runnerParameters(), 'output_config' => $format], [runnerWeather(), runnerSum()])
        ->withTracing(runnerTracer($exporter), conversationId: 'support-ticket-4521')
        ->runUntilDone();

    $spans = runnerSpans($exporter);
    $run = $spans['anthropic.messages.tool_runner'];
    $weather = $spans['anthropic.custom_tool_use get_weather'];

    expect(array_keys($spans))->toBe(['anthropic.custom_tool_use get_weather', 'anthropic.custom_tool_use calculate_sum', 'anthropic.messages.tool_runner'])
        ->and($run->getKind())->toBe(SpanKind::KIND_INTERNAL)
        ->and($run->getStatus()->getCode())->toBe(StatusCode::STATUS_OK)
        ->and($run->getAttributes()->toArray())->toBe([
            'gen_ai.operation.name' => 'invoke_agent',
            'gen_ai.provider.name' => 'anthropic',
            'gen_ai.request.model' => 'claude-haiku-4-5',
            'gen_ai.output.type' => 'json',
            'gen_ai.conversation.id' => 'support-ticket-4521',
        ])
        ->and($weather->getParentSpanId())->toBe($run->getSpanId())
        ->and($weather->getStatus()->getCode())->toBe(StatusCode::STATUS_OK)
        ->and($weather->getAttributes()->toArray())->toBe([
            'gen_ai.operation.name' => 'execute_tool',
            'gen_ai.provider.name' => 'anthropic',
            'gen_ai.tool.name' => 'get_weather',
            'gen_ai.tool.call.id' => 'toolu_01A09q90qw90lq917835lq9',
            'gen_ai.tool.type' => 'function',
            'gen_ai.tool.description' => 'Get the current weather in a given location.',
            'gen_ai.conversation.id' => 'support-ticket-4521',
        ]);
});

test('a tool that throws fails its span with tool_error and nothing of its message, and a failed request the run with its error type', function () {
    $exporter = new InMemoryExporter;
    $failing = Tool::make('get_weather', fn (string $location): string => throw new RuntimeException('SQLSTATE[42S02]: the weather table is missing'));
    $fake = new ClientFake([runnerCalls(), OverloadedException::fake()]);

    expect(fn () => $fake->messages()->toolRunner(runnerParameters(), [$failing, runnerSum()])->withTracing(runnerTracer($exporter))->runUntilDone())
        ->toThrow(OverloadedException::class);

    $spans = runnerSpans($exporter);
    $tool = $spans['anthropic.custom_tool_use get_weather'];
    $run = $spans['anthropic.messages.tool_runner'];

    expect($tool->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($tool->getStatus()->getDescription())->toBe('')
        ->and($tool->getAttributes()->get('error.type'))->toBe('tool_error')
        ->and($tool->getEvents())->toBeEmpty()
        ->and(json_encode($tool->getAttributes()->toArray()))->not->toContain('SQLSTATE')
        ->and($run->getStatus()->getCode())->toBe(StatusCode::STATUS_ERROR)
        ->and($run->getAttributes()->get('error.type'))->toBe('overloaded_error')
        ->and($run->getEvents())->toBeEmpty();
});

test('a call that starts while the caller reads a stream still nests under the run', function () {
    $exporter = new InMemoryExporter;
    $fake = new ClientFake([CreateStreamedResponse::fake(runnerCalls()), CreateStreamedResponse::fake(runnerAnswer())]);
    $runner = $fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], stream: true, runToolsEagerly: true)
        ->withTracing(runnerTracer($exporter));

    foreach ($runner as $stream) {
        foreach ($stream as $event) {
            //
        }
    }

    $spans = runnerSpans($exporter);

    expect($spans['anthropic.custom_tool_use get_weather']->getParentSpanId())->toBe($spans['anthropic.messages.tool_runner']->getSpanId())
        ->and($spans['anthropic.custom_tool_use calculate_sum']->getParentSpanId())->toBe($spans['anthropic.messages.tool_runner']->getSpanId());
});

test('the run\'s requests get their spans from the middleware, under the run\'s', function () {
    $exporter = new InMemoryExporter;
    $tracer = runnerTracer($exporter);
    $answer = fn ($reply): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($reply->toArray()));
    $client = Anthropic::factory()
        ->withApiKey('foo')
        ->withHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([$answer(runnerCalls()), $answer(runnerAnswer())]))]))
        ->withMiddleware(new OpenTelemetryMiddleware($tracer))
        ->make();

    $client->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()], thread: false)->withTracing($tracer)->runUntilDone();

    $run = runnerSpans($exporter)['anthropic.messages.tool_runner'];
    $requests = array_values(array_filter(iterator_to_array($exporter->getSpans()), fn (ImmutableSpan $span): bool => $span->getName() === 'anthropic.messages.create'));

    expect($requests)->toHaveCount(2)
        ->and(array_map(fn (ImmutableSpan $span): string => $span->getParentSpanId(), $requests))->toBe([$run->getSpanId(), $run->getSpanId()]);
});

test('a runner stopped early ends its span with no status', function () {
    $exporter = new InMemoryExporter;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);

    foreach ($fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()])->withTracing(runnerTracer($exporter)) as $reply) {
        break;
    }

    expect(runnerSpans($exporter)['anthropic.messages.tool_runner']->getStatus()->getCode())->toBe(StatusCode::STATUS_UNSET);
});

test('the run\'s span is current only while the runner works, never for the caller\'s code between turns', function () {
    $exporter = new InMemoryExporter;
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $current = [];

    foreach ($fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()])->withTracing(runnerTracer($exporter)) as $reply) {
        $current[] = Span::getCurrent()->getContext()->getSpanId();
    }

    expect($current)->toHaveCount(2)
        ->and($current)->not->toContain(runnerSpans($exporter)['anthropic.messages.tool_runner']->getSpanId());
});

test('a tool call\'s span is current while the tool runs, and a description that isn\'t UTF-8 is left off it', function () {
    $exporter = new InMemoryExporter;
    $current = null;
    $weather = Tool::make('get_weather', function (string $location) use (&$current): string {
        $current = Span::getCurrent()->getContext()->getSpanId();

        return '20°C';
    }, "The weather in a caf\xE9.");
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);
    $fake->messages()->toolRunner(runnerParameters(), [$weather, runnerSum()], thread: false)->withTracing(runnerTracer($exporter))->runUntilDone();
    $span = runnerSpans($exporter)['anthropic.custom_tool_use get_weather'];

    expect($current)->toBe($span->getSpanId())
        ->and($span->getAttributes()->get('gen_ai.tool.description'))->toBeNull();
});

test('a tracer that throws never fails the run', function () {
    $tracer = Mockery::mock(TracerInterface::class);
    $tracer->shouldReceive('spanBuilder')->andThrow(new RuntimeException('the exporter is down'));
    $fake = new ClientFake([runnerCalls(), runnerAnswer()]);

    expect($fake->messages()->toolRunner(runnerParameters(), [runnerWeather(), runnerSum()])->withTracing($tracer)->runUntilDone()->content[0]->text)
        ->toBe('It is 20°C and sunny in Paris, and 15 + 27 is 42.');
});
