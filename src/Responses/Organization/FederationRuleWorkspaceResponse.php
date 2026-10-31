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
 * A workspace a federation rule is enabled for: `createdAt` when it was enabled there, `createdByActorId` the `user_`
 * or `svac_` ID of who enabled it (null when unknown), and `workspaceName` the workspace's name, which a list fills
 * and an enabling call leaves null. Both nullable fields are re-serialized only when not null, so a null the API sent
 * stays as it came and none is added.
 *
 * @implements ResponseContract<array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>
 */
class FederationRuleWorkspaceResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $federationRuleId,
        public readonly string $workspaceId,
        public readonly ?string $workspaceName,
        public readonly string $createdAt,
        public readonly ?string $createdByActorId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, created_at: string, created_by_actor_id?: string|null, federation_rule_id: string, workspace_id: string, workspace_name?: string|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['federation_rule_id'],
            $attributes['workspace_id'],
            $attributes['workspace_name'] ?? null,
            $attributes['created_at'],
            $attributes['created_by_actor_id'] ?? null,
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
            'federation_rule_id' => $this->federationRuleId,
            'workspace_id' => $this->workspaceId,
            'created_at' => $this->createdAt,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->workspaceName !== null) {
            $result['workspace_name'] = $this->workspaceName;
        }

        if ($this->createdByActorId !== null) {
            $result['created_by_actor_id'] = $this->createdByActorId;
        }

        return array_replace($this->attributes, $result);
    }
}
