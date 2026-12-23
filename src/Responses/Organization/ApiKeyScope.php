<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Where an API key belongs: `type` `workspace` with its `workspaceId` (the workspace's own ID, the Default
 * Workspace's included), or `organization` for a key with no workspace (an Admin API key, or a personal or service account
 * key that works across workspaces), whose `workspaceId` is null.
 */
class ApiKeyScope
{
    /**
     * @param  array{type: string, workspace_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $workspaceId,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, workspace_id?: string}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['workspace_id'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, workspace_id?: string}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        if ($this->workspaceId !== null) {
            $result['workspace_id'] = $this->workspaceId;
        }

        return array_replace($this->attributes, $result);
    }
}
