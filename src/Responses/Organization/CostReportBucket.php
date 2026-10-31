<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One daily time bucket of a cost report: `startingAt` (inclusive) and `endingAt` (exclusive) as RFC 3339
 * timestamps, and its `results`, one per combination of the grouped dimensions, or none for a day without costs.
 */
class CostReportBucket
{
    /**
     * @param  array<int, CostReportResult>  $results
     * @param  array{ending_at: string, results: array<int, array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}>, starting_at: string}  $attributes
     */
    private function __construct(
        public readonly string $startingAt,
        public readonly string $endingAt,
        public readonly array $results,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{ending_at: string, results: array<int, array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}>, starting_at: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['starting_at'],
            $attributes['ending_at'],
            array_map(CostReportResult::from(...), $attributes['results']),
            $attributes,
        );
    }

    /**
     * @return array{ending_at: string, results: array<int, array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}>, starting_at: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'starting_at' => $this->startingAt,
            'ending_at' => $this->endingAt,
            'results' => array_map(static fn (CostReportResult $result): array => $result->toArray(), $this->results),
        ]);
    }
}
