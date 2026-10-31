<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One cost item of a cost report's time bucket: `amount` in the currency's lowest units (cents) as a decimal string
 * (`'123.45'` in `USD` is $1.23), never a float, and the dimensions it's grouped by. `workspaceId` is null unless the
 * report is grouped by `workspace_id` (and for the Default Workspace); `description` and the fields parsed from it
 * (`costType`, `model`, `tokenType`, `serviceTier`, `contextWindow`, `inferenceGeo`, `speed`) are null unless it's
 * grouped by `description`, and the token fields are null for a cost that isn't tokens, such as web search.
 */
class CostReportResult
{
    /**
     * @param  array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $amount,
        public readonly string $currency,
        public readonly ?string $workspaceId,
        public readonly ?string $description,
        public readonly ?string $costType,
        public readonly ?string $model,
        public readonly ?string $tokenType,
        public readonly ?string $serviceTier,
        public readonly ?string $contextWindow,
        public readonly ?string $inferenceGeo,
        public readonly ?string $speed,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['amount'],
            $attributes['currency'],
            $attributes['workspace_id'] ?? null,
            $attributes['description'] ?? null,
            $attributes['cost_type'] ?? null,
            $attributes['model'] ?? null,
            $attributes['token_type'] ?? null,
            $attributes['service_tier'] ?? null,
            $attributes['context_window'] ?? null,
            $attributes['inference_geo'] ?? null,
            $attributes['speed'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{amount: string, context_window?: string|null, cost_type?: string|null, currency: string, description?: string|null, inference_geo?: string|null, model?: string|null, service_tier?: string|null, speed?: string|null, token_type?: string|null, workspace_id?: string|null}
     */
    public function toArray(): array
    {
        $result = [
            'amount' => $this->amount,
            'currency' => $this->currency,
        ];

        // each dimension only when it has a value: the null an ungrouped report sends stays as it came
        $dimensions = [
            'workspace_id' => $this->workspaceId,
            'description' => $this->description,
            'cost_type' => $this->costType,
            'model' => $this->model,
            'token_type' => $this->tokenType,
            'service_tier' => $this->serviceTier,
            'context_window' => $this->contextWindow,
            'inference_geo' => $this->inferenceGeo,
            'speed' => $this->speed,
        ];

        foreach ($dimensions as $key => $value) {
            if ($value !== null) {
                $result[$key] = $value;
            }
        }

        return array_replace($this->attributes, $result);
    }
}
