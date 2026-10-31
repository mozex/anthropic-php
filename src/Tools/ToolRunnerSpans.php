<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Exceptions\ConnectionException;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\TimeoutException;
use Anthropic\Middleware\OpenTelemetryMiddleware;
use Closure;
use Generator;
use LogicException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ScopeInterface;
use Throwable;

/**
 * A tool runner's spans, as the official PHP SDK's runner records them (v1.3.0): an `anthropic.messages.tool_runner`
 * span for the run and an `anthropic.custom_tool_use {name}` span for each tool call under it, with the SDK's
 * attribute names. No tool's input or result is recorded, and an error status carries only its type, since a tool's
 * message can hold what a trace shouldn't. A failure to record never changes what the run does.
 *
 * @internal
 */
class ToolRunnerSpans
{
    /**
     * The run's span in a context: the parent of every tool call's span, a call started while the caller reads a
     * stream (outside the run's steps) included.
     */
    private ?ContextInterface $run = null;

    public function __construct(
        private readonly ?TracerInterface $tracer = null,
        private readonly ?string $conversationId = null,
    ) {
        if (! interface_exists(TracerInterface::class)) {
            throw new LogicException('withTracing() needs the open-telemetry/api package: composer require open-telemetry/api');
        }
    }

    /**
     * Runs the loop's steps under the run's span: each step (a request sent, or the tools run and the next request
     * sent) with the span current, and the caller's code between two steps without it. It ends `OK`, with an error
     * status when a step throws, and with none when the caller stops early.
     *
     * @template T
     *
     * @param  Generator<int, T>  $steps
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, T>
     */
    public function run(Generator $steps, array $parameters): Generator
    {
        $span = self::quietly(fn (): SpanInterface => $this->tracer()
            ->spanBuilder('anthropic.messages.tool_runner')
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttributes($this->runAttributes($parameters))
            ->startSpan());
        $this->run = $span === null ? null : self::quietly(fn (): ContextInterface => $span->storeInContext(Context::getCurrent()));
        $started = false;

        try {
            while (true) {
                $scope = self::quietly(fn (): ?ScopeInterface => $this->run?->activate());

                try {
                    if ($started) {
                        $steps->next();
                    } else {
                        $steps->rewind();
                        $started = true;
                    }

                    if (! $steps->valid()) {
                        break;
                    }

                    $item = $steps->current();
                } catch (Throwable $e) {
                    self::quietly(fn () => $span?->setStatus(StatusCode::STATUS_ERROR)->setAttribute('error.type', self::errorType($e)));

                    throw $e;
                } finally {
                    self::quietly(fn () => $scope?->detach());
                }

                yield $item;
            }

            self::quietly(fn () => $span?->setStatus(StatusCode::STATUS_OK));
        } finally {
            self::quietly(fn () => $span?->end());
            $this->run = null;
        }
    }

    /**
     * Runs one tool call under its span, a child of the run's, current while the tool runs so a request the tool makes
     * nests under it. It ends `OK`, or with `error.type: tool_error` for an `is_error` result.
     *
     * @param  array<array-key, mixed>  $call
     * @param  array<array-key, mixed>  $definition
     * @param  Closure(): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    public function toolCall(array $call, array $definition, Closure $run): array
    {
        $span = self::quietly(function () use ($call, $definition): SpanInterface {
            $name = is_string($call['name'] ?? null) ? $call['name'] : '';
            $builder = $this->tracer()
                ->spanBuilder($name === '' ? 'anthropic.custom_tool_use' : "anthropic.custom_tool_use {$name}")
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                ->setAttributes($this->toolAttributes($call, $definition, $name));

            return ($this->run === null ? $builder : $builder->setParent($this->run))->startSpan();
        });

        if ($span === null) {
            return $run();
        }

        $scope = self::quietly(fn (): ScopeInterface => $span->activate());
        $result = null;

        try {
            return $result = $run();
        } finally {
            self::quietly(fn () => $scope?->detach());
            self::quietly(function () use ($span, $result): void {
                if ($result === null || ($result['is_error'] ?? false) === true) {
                    $span->setStatus(StatusCode::STATUS_ERROR)->setAttribute('error.type', 'tool_error');
                } else {
                    $span->setStatus(StatusCode::STATUS_OK);
                }

                $span->end();
            });
        }
    }

    private function tracer(): TracerInterface
    {
        return $this->tracer ?? Globals::tracerProvider()->getTracer(OpenTelemetryMiddleware::SCOPE);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, string>
     */
    private function runAttributes(array $parameters): array
    {
        $outputConfig = is_array($parameters['output_config'] ?? null) ? $parameters['output_config'] : [];
        $format = is_array($outputConfig['format'] ?? null) ? $outputConfig['format'] : [];
        $outputFormat = is_array($parameters['output_format'] ?? null) ? $parameters['output_format'] : [];

        return array_filter([
            'gen_ai.operation.name' => 'invoke_agent',
            'gen_ai.provider.name' => 'anthropic',
            'gen_ai.request.model' => is_string($parameters['model'] ?? null) ? $parameters['model'] : '',
            'gen_ai.output.type' => in_array('json_schema', [$format['type'] ?? null, $outputFormat['type'] ?? null], true) ? 'json' : '',
            'gen_ai.conversation.id' => $this->conversationId ?? '',
        ], fn (string $value): bool => $value !== '');
    }

    /**
     * @param  array<array-key, mixed>  $call
     * @param  array<array-key, mixed>  $definition
     * @return array<string, string>
     */
    private function toolAttributes(array $call, array $definition, string $name): array
    {
        $description = is_string($definition['description'] ?? null) ? $definition['description'] : '';

        return array_filter([
            'gen_ai.operation.name' => 'execute_tool',
            'gen_ai.provider.name' => 'anthropic',
            'gen_ai.tool.name' => $name,
            'gen_ai.tool.call.id' => is_string($call['id'] ?? null) ? $call['id'] : '',
            'gen_ai.tool.type' => 'function',
            'anthropic.toolset.name' => is_string($call['toolset_name'] ?? null) ? $call['toolset_name'] : '',
            // an exporter fails on a string that isn't UTF-8, and drops every span it exports with it
            'gen_ai.tool.description' => preg_match('//u', $description) === 1 ? $description : '',
            'gen_ai.conversation.id' => $this->conversationId ?? '',
        ], fn (string $value): bool => $value !== '');
    }

    /**
     * The API's error type, the status for an error without one, or what failed on the way.
     */
    private static function errorType(Throwable $e): string
    {
        return match (true) {
            $e instanceof ErrorException => $e->getErrorType() ?? (string) $e->getStatusCode(),
            $e instanceof TimeoutException => 'client_timeout_error',
            $e instanceof ConnectionException => 'connection_error',
            default => 'client_error',
        };
    }

    /**
     * Runs a telemetry call, whose failure must not reach the run: null when it throws.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T|null
     */
    private static function quietly(Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable) {
            return null;
        }
    }
}
