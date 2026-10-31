<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class DeletedWorkspaceMemberResponseFixture
{
    // the workspace members reference's example
    public const ATTRIBUTES = [
        'type' => 'workspace_member_deleted',
        'user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu',
        'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
    ];
}
