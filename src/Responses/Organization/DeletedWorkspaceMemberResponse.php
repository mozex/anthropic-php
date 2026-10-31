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
 * The answer to removing a member from a workspace: `type` `workspace_member_deleted`, with the user's and the
 * workspace's IDs (no `id` of its own).
 *
 * @implements ResponseContract<array{type: string, user_id: string, workspace_id: string}>
 */
class DeletedWorkspaceMemberResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, user_id: string, workspace_id: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, user_id: string, workspace_id: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $userId,
        public readonly string $workspaceId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, user_id: string, workspace_id: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['user_id'],
            $attributes['workspace_id'],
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
        ]);
    }
}
