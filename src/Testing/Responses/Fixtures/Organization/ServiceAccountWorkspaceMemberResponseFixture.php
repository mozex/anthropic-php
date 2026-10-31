<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ServiceAccountWorkspaceMemberResponseFixture
{
    // the service account workspace references' example, the same on both sides
    public const ATTRIBUTES = [
        'created_by_actor_id' => 'created_by_actor_id',
        'implicit' => true,
        'service_account_id' => 'service_account_id',
        'type' => 'service_account_workspace_member',
        'workspace_id' => 'workspace_id',
        'workspace_role' => 'workspace_admin',
    ];
}
