<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Organization\Fakeable;

/**
 * A member of a workspace: `workspaceRole` their role there (`workspace_user`, `workspace_restricted_developer`,
 * `workspace_developer`, `workspace_admin` or `workspace_billing`).
 *
 * @implements ResponseContract<array{type: string, user_id: string, workspace_id: string, workspace_role: string}>
 */
class WorkspaceMemberResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, user_id: string, workspace_id: string, workspace_role: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, user_id: string, workspace_id: string, workspace_role: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $userId,
        public readonly string $workspaceId,
        public readonly string $workspaceRole,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, user_id: string, workspace_id: string, workspace_role: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['user_id'],
            $attributes['workspace_id'],
            $attributes['workspace_role'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'type' => $this->type,
            'user_id' => $this->userId,
            'workspace_id' => $this->workspaceId,
            'workspace_role' => $this->workspaceRole,
        ]);
    }
}
