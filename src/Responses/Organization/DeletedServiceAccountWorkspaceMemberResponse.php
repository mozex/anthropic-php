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
 * The answer to removing a service account from a workspace, from either side: `type`
 * `service_account_workspace_member_deleted`, with the IDs the request named (no `id` of its own). The removal is
 * idempotent, so it answers the same when there was nothing to remove.
 *
 * @implements ResponseContract<array{type: string, service_account_id: string, workspace_id: string}>
 */
class DeletedServiceAccountWorkspaceMemberResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, service_account_id: string, workspace_id: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, service_account_id: string, workspace_id: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $serviceAccountId,
        public readonly string $workspaceId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, service_account_id: string, workspace_id: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['service_account_id'],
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
            'service_account_id' => $this->serviceAccountId,
            'workspace_id' => $this->workspaceId,
        ]);
    }
}
