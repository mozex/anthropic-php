<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ApiKeyResponseFixture
{
    // the API keys reference's example, in 2026-10-21's shape
    public const ATTRIBUTES = [
        'id' => 'apikey_01Rj2N8SVvo6BePZj99NhmiT',
        'created_at' => '2024-10-30T23:58:27.427722Z',
        'created_by' => [
            'id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu',
            'type' => 'user',
        ],
        'expires_at' => '2024-10-30T23:58:27.427722Z',
        'name' => 'Developer Key',
        'partial_key_hint' => 'sk-ant-api03-R2D...igAA',
        'principal' => [
            'type' => 'user_actor',
            'user_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu',
        ],
        'scope' => [
            'type' => 'workspace',
            'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
        ],
        'status' => 'active',
        'type' => 'api_key',
    ];
}
