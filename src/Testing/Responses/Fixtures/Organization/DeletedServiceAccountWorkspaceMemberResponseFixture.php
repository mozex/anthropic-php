<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class DeletedServiceAccountWorkspaceMemberResponseFixture
{
    // the service account workspace references' example, the same on both sides
    public const ATTRIBUTES = [
        'service_account_id' => 'service_account_id',
        'type' => 'service_account_workspace_member_deleted',
        'workspace_id' => 'workspace_id',
    ];
}
