<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Where a workspace keeps its data and runs inference: `workspaceGeo` the region its data is stored in (`us`, fixed
 * once the workspace is created), `allowedInferenceGeos` the geos its requests may run in (a list such as `['us']`,
 * or the string `unrestricted` for every geo), and `defaultInferenceGeo` the one a request that names none runs in.
 */
class WorkspaceDataResidency
{
    /**
     * @param  array<int, string>|string  $allowedInferenceGeos
     * @param  array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}  $attributes
     */
    private function __construct(
        public readonly array|string $allowedInferenceGeos,
        public readonly string $defaultInferenceGeo,
        public readonly string $workspaceGeo,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['allowed_inference_geos'],
            $attributes['default_inference_geo'],
            $attributes['workspace_geo'],
            $attributes,
        );
    }

    /**
     * @return array{allowed_inference_geos: array<int, string>|string, default_inference_geo: string, workspace_geo: string}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'allowed_inference_geos' => $this->allowedInferenceGeos,
            'default_inference_geo' => $this->defaultInferenceGeo,
            'workspace_geo' => $this->workspaceGeo,
        ]);
    }
}
