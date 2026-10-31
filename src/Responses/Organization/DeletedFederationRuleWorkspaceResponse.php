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
 * The answer to disabling a federation rule for a workspace: `type` `federation_rule_workspace_deleted`, with the IDs
 * the request named (no `id` of its own). It's idempotent, so it answers the same when the rule wasn't enabled there.
 *
 * @implements ResponseContract<array{type: string, federation_rule_id: string, workspace_id: string}>
 */
class DeletedFederationRuleWorkspaceResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, federation_rule_id: string, workspace_id: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, federation_rule_id: string, workspace_id: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $federationRuleId,
        public readonly string $workspaceId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, federation_rule_id: string, workspace_id: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['federation_rule_id'],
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
            'federation_rule_id' => $this->federationRuleId,
            'workspace_id' => $this->workspaceId,
        ]);
    }
}
