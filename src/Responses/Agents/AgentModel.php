<?php

declare(strict_types=1);

namespace Anthropic\Responses\Agents;

/**
 * The model an agent runs on: `effort` its level (`low` to `max`), read from the `{type}` object the API answers with,
 * `speed` `standard` or `fast`, and `inferenceGeo` where its requests are served (each null when the API sends none).
 * An update takes `['id' => ..., 'effort' => 'high']`, and replaces the whole model.
 *
 * @phpstan-type AgentModelShape array{id: string, effort?: array{type: string}|null, inference_geo?: string|null, speed?: string|null}
 */
class AgentModel
{
    /**
     * @param  AgentModelShape  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly ?string $effort,
        public readonly ?string $inferenceGeo,
        public readonly ?string $speed,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  AgentModelShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['id'],
            $attributes['effort']['type'] ?? null,
            $attributes['inference_geo'] ?? null,
            $attributes['speed'] ?? null,
            $attributes,
        );
    }

    /**
     * @return AgentModelShape
     */
    public function toArray(): array
    {
        $result = [
            'id' => $this->id,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->inferenceGeo !== null) {
            $result['inference_geo'] = $this->inferenceGeo;
        }

        if ($this->speed !== null) {
            $result['speed'] = $this->speed;
        }

        return array_replace($this->attributes, $result);
    }
}
