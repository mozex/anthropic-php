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
 * A service account's membership in a workspace, the same from either side: `workspaceRole` its role there
 * (`workspace_user`, `workspace_restricted_developer`, `workspace_developer` or `workspace_admin`), `implicit` true
 * for the Default Workspace membership every service account has until it's added there explicitly (always
 * `workspace_user`, and it can't be removed), `createdByActorId` the `user_` or `svac_` ID of who added it. Both
 * nullable fields are re-serialized only when not null, so a null the API sent stays as it came and none is added.
 *
 * @implements ResponseContract<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>
 */
class ServiceAccountWorkspaceMemberResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $serviceAccountId,
        public readonly string $workspaceId,
        public readonly string $workspaceRole,
        public readonly ?bool $implicit,
        public readonly ?string $createdByActorId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, created_by_actor_id?: string|null, implicit?: bool|null, service_account_id: string, workspace_id: string, workspace_role: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['service_account_id'],
            $attributes['workspace_id'],
            $attributes['workspace_role'],
            $attributes['implicit'] ?? null,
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
            'service_account_id' => $this->serviceAccountId,
            'workspace_id' => $this->workspaceId,
            'workspace_role' => $this->workspaceRole,
        ];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->implicit !== null) {
            $result['implicit'] = $this->implicit;
        }

        if ($this->createdByActorId !== null) {
            $result['created_by_actor_id'] = $this->createdByActorId;
        }

        return array_replace($this->attributes, $result);
    }
}
