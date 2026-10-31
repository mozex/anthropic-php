<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class InviteResponseFixture
{
    // the invites reference's example
    public const ATTRIBUTES = [
        'id' => 'invite_015gWxCN9Hfg2QhZwTK7Mdeu',
        'accepted_at' => '2019-12-27T18:11:19.117Z',
        'email' => 'user@emaildomain.com',
        'expires_at' => '2024-11-20T23:58:27.427722Z',
        'invited_at' => '2024-10-30T23:58:27.427722Z',
        'rbac_group_ids' => [
            'string',
        ],
        'role' => 'admin',
        'status' => 'pending',
        'type' => 'invite',
    ];
}
