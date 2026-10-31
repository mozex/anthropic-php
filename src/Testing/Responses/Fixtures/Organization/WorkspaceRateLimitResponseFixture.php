<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class WorkspaceRateLimitResponseFixture
{
    // the workspace rate limits reference's example, in 2026-10-21's shape
    public const ATTRIBUTES = [
        'group' => [
            'id' => 'id',
            'display_name' => 'display_name',
            'type' => 'model_group',
        ],
        'limits' => [
            [
                'org_limit' => 0,
                'source' => [
                    'type' => 'workspace',
                ],
                'type' => 'type',
                'value' => 0,
            ],
        ],
        'models' => [
            'string',
        ],
        'rate_limit_id' => 'rate_limit_id',
        'type' => 'workspace_rate_limit',
        'workspace_id' => 'workspace_id',
    ];
}
